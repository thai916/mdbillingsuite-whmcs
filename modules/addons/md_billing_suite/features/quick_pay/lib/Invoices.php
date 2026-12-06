<?php
/**
 * MD Quick Pay — invoice facts via the WHMCS GetInvoice API, plus guest tokens.
 */

namespace MdBillingSuite\QuickPay;

use WHMCS\Database\Capsule;

if (!defined('MDBS_QP_LIB')) {
    die('This file cannot be accessed directly');
}

final class InvoiceService
{
    /**
     * Current invoice facts. Balance is the *outstanding* amount reported by WHMCS
     * (after credits and payments), not the original total.
     *
     * @return array{found:bool,id:int,userId:int,status:string,paymentMethod:string,currency:string,balancePaise:int,number:string,dueDate:string}
     */
    public static function facts(int $invoiceId): array
    {
        $none = ['found' => false, 'id' => $invoiceId, 'userId' => 0, 'status' => '', 'paymentMethod' => '',
            'currency' => '', 'balancePaise' => 0, 'number' => '', 'dueDate' => ''];
        if ($invoiceId <= 0) {
            return $none;
        }
        $r = localAPI('GetInvoice', ['invoiceid' => $invoiceId]);
        if (!is_array($r) || ($r['result'] ?? '') !== 'success') {
            return $none;
        }
        $userId = (int) ($r['userid'] ?? 0);
        $currency = (string) Capsule::table('tblclients')
            ->join('tblcurrencies', 'tblclients.currency', '=', 'tblcurrencies.id')
            ->where('tblclients.id', $userId)->value('tblcurrencies.code');
        try {
            $balance = Money::toPaise($r['balance'] ?? '0');
        } catch (\InvalidArgumentException $e) {
            return $none; // fail closed on a balance we cannot interpret exactly
        }
        $number = trim((string) ($r['invoicenum'] ?? ''));
        return [
            'found' => true,
            'id' => $invoiceId,
            'userId' => $userId,
            'status' => (string) ($r['status'] ?? ''),
            'paymentMethod' => (string) ($r['paymentmethod'] ?? ''),
            'currency' => $currency,
            'balancePaise' => $balance,
            'number' => $number !== '' ? $number : (string) $invoiceId,
            'dueDate' => (string) ($r['duedate'] ?? ''),
        ];
    }

    public static function eligibility(array $facts): string
    {
        return Eligibility::check($facts, Services::gatewayConfig()->moduleName());
    }

    /**
     * An existing WHMCS transaction with this gateway transaction id, if any.
     *
     * @return array{id:int,invoiceId:int,amountPaise:int}|null
     */
    public static function existingTransaction(string $transId): ?array
    {
        $row = Capsule::table('tblaccounts')->where('transid', $transId)->where('amountin', '>', 0)->orderBy('id')->first();
        if (!$row) {
            // A refund or other row with the same id still means "do not record again".
            $row = Capsule::table('tblaccounts')->where('transid', $transId)->orderBy('id')->first();
            if (!$row) {
                return null;
            }
        }
        return [
            'id' => (int) $row->id,
            'invoiceId' => (int) $row->invoiceid,
            'amountPaise' => Money::toPaise((string) $row->amountin),
        ];
    }
}

final class TokenService
{
    private const TABLE = 'mod_md_quickpay_tokens';

    /**
     * Permanent URL token for an invoice (created on first use). Returns null when the
     * token has been revoked or secrets are unavailable. Local only: no Razorpay call.
     */
    public static function tokenFor(int $invoiceId, int $ownerId): ?string
    {
        $secret = Secrets::get('token_secret');
        if ($secret === null || $invoiceId <= 0 || $ownerId <= 0) {
            return null;
        }
        $row = Capsule::table(self::TABLE)->where('invoice_id', $invoiceId)->first();
        if (!$row) {
            $seed = Security::randomHex(16);
            $token = Security::deriveToken($secret, $invoiceId, $ownerId, $seed);
            Capsule::table(self::TABLE)->insertOrIgnore([
                'invoice_id' => $invoiceId, 'client_id' => $ownerId, 'seed' => $seed,
                'token_hash' => Security::tokenHash($token), 'status' => 'active',
                'created_at' => date('Y-m-d H:i:s', Services::now()),
            ]);
            $row = Capsule::table(self::TABLE)->where('invoice_id', $invoiceId)->first();
            if (!$row) {
                return null;
            }
        }
        if ($row->status !== 'active') {
            return null;
        }
        if ((int) $row->client_id !== $ownerId) {
            // Invoice changed owner: the old URL must stop working.
            return self::reseed($invoiceId, $ownerId, $secret);
        }
        return Security::deriveToken($secret, $invoiceId, $ownerId, (string) $row->seed);
    }

    private static function reseed(int $invoiceId, int $ownerId, string $secret): string
    {
        $seed = Security::randomHex(16);
        $token = Security::deriveToken($secret, $invoiceId, $ownerId, $seed);
        Capsule::table(self::TABLE)->where('invoice_id', $invoiceId)->update([
            'client_id' => $ownerId, 'seed' => $seed, 'token_hash' => Security::tokenHash($token),
            'status' => 'active', 'revoked_at' => null,
        ]);
        return $token;
    }

    /** @return array{invoice_id:int,client_id:int,token_hash:string}|null */
    public static function resolve($token): ?array
    {
        if (!Security::isTokenShape($token)) {
            return null;
        }
        $secret = Secrets::get('token_secret');
        if ($secret === null) {
            return null;
        }
        $hash = Security::tokenHash($token);
        $row = Capsule::table(self::TABLE)->where('token_hash', $hash)->first();
        if (!$row || $row->status !== 'active') {
            return null;
        }
        $owner = Capsule::table('tblinvoices')->where('id', $row->invoice_id)->value('userid');
        if ($owner === null) {
            return null;
        }
        $expected = Security::deriveToken($secret, (int) $row->invoice_id, (int) $owner, (string) $row->seed);
        if (!hash_equals($expected, $token)) {
            return null; // owner changed since issue
        }
        return ['invoice_id' => (int) $row->invoice_id, 'client_id' => (int) $owner, 'token_hash' => $hash];
    }

    public static function revoke(int $invoiceId): bool
    {
        return (bool) Capsule::table(self::TABLE)->where('invoice_id', $invoiceId)->where('status', 'active')
            ->update(['status' => 'revoked', 'revoked_at' => date('Y-m-d H:i:s', Services::now())]);
    }

    /** Issue a brand-new URL (old one stops working). */
    public static function regenerate(int $invoiceId, int $ownerId): ?string
    {
        $secret = Secrets::get('token_secret');
        if ($secret === null) {
            return null;
        }
        if (!Capsule::table(self::TABLE)->where('invoice_id', $invoiceId)->exists()) {
            return self::tokenFor($invoiceId, $ownerId);
        }
        return self::reseed($invoiceId, $ownerId, $secret);
    }

    public static function status(int $invoiceId): ?string
    {
        $s = Capsule::table(self::TABLE)->where('invoice_id', $invoiceId)->value('status');
        return $s === null ? null : (string) $s;
    }
}
