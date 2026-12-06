<?php
/**
 * Local WHMCS test data. Everything created here is tagged so it can be removed again.
 *   client  : email mdqp-test-*@example.invalid
 *   currency: INR (only if it did not exist; remembered in tblconfiguration-free marker file)
 */

use WHMCS\Database\Capsule;

final class Fixtures
{
    public const EMAIL_DOMAIN = '@example.invalid';
    private static function marker(): string
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mdqp_fixture_marker.json';
    }

    public static function ensureInr(): int
    {
        $id = Capsule::table('tblcurrencies')->where('code', 'INR')->value('id');
        if ($id) {
            return (int) $id;
        }
        $cols = array_column(Capsule::select('SHOW COLUMNS FROM tblcurrencies'), 'Field');
        $row = ['code' => 'INR', 'prefix' => 'Rs ', 'suffix' => ' INR', 'format' => 1, 'rate' => '75.00000', 'default' => 0];
        if (in_array('rate', $cols, true) === false) {
            unset($row['rate']);
        }
        $id = (int) Capsule::table('tblcurrencies')->insertGetId($row);
        file_put_contents(self::marker(), json_encode(['inr_currency_id' => $id]));
        return $id;
    }

    public static function newClient(string $currencyCode = 'INR'): int
    {
        $cur = $currencyCode === 'INR' ? self::ensureInr() : (int) Capsule::table('tblcurrencies')->where('code', $currencyCode)->value('id');
        $r = localAPI('AddClient', [
            'firstname' => 'MDQP', 'lastname' => 'Test', 'email' => 'mdqp-test-' . bin2hex(random_bytes(4)) . self::EMAIL_DOMAIN,
            'address1' => '1 Test Road', 'city' => 'Testville', 'state' => 'Karnataka', 'postcode' => '560001', 'country' => 'IN',
            'phonenumber' => '9999999999', 'password2' => bin2hex(random_bytes(12)) . 'Aa1!', 'currency' => $cur, 'noemail' => true,
        ]);
        if (($r['result'] ?? '') !== 'success') {
            throw new RuntimeException('AddClient failed: ' . json_encode($r));
        }
        return (int) $r['clientid'];
    }

    /** @return int invoice id. $amount is a decimal string. */
    public static function newInvoice(int $clientId, string $amount = '500.00', string $gateway = 'razorpay', array $extra = []): int
    {
        $r = localAPI('CreateInvoice', array_merge([
            'userid' => $clientId, 'date' => date('Y-m-d'), 'duedate' => date('Y-m-d', time() + 86400 * 7),
            'paymentmethod' => $gateway, 'sendinvoice' => false, 'itemdescription1' => 'MDQP test item',
            'itemamount1' => $amount, 'itemtaxed1' => 0,
        ], $extra));
        if (($r['result'] ?? '') !== 'success') {
            throw new RuntimeException('CreateInvoice failed: ' . json_encode($r));
        }
        return (int) $r['invoiceid'];
    }

    public static function deleteClient(int $clientId): void
    {
        // DeleteClient leaves transaction rows behind; remove only this test client's.
        Capsule::table('tblaccounts')->where('userid', $clientId)->delete();
        localAPI('DeleteClient', ['clientid' => $clientId, 'deleteusers' => true]);
    }

    /** Remove every test client (and with them their invoices/transactions). */
    public static function purgeTestClients(): int
    {
        $n = 0;
        foreach (Capsule::table('tblclients')->where('email', 'like', 'mdqp-test-%' . self::EMAIL_DOMAIN)->pluck('id') as $id) {
            self::deleteClient((int) $id);
            $n++;
        }
        return $n;
    }

    public static function purgeInrIfWeCreatedIt(): bool
    {
        $m = self::marker();
        if (!is_file($m)) {
            return false;
        }
        $id = (int) (json_decode((string) file_get_contents($m), true)['inr_currency_id'] ?? 0);
        $inUse = Capsule::table('tblclients')->where('currency', $id)->exists();
        if ($id > 0 && !$inUse) {
            Capsule::table('tblcurrencies')->where('id', $id)->where('code', 'INR')->delete();
            unlink($m);
            return true;
        }
        return false;
    }

    /**
     * Emulates WHMCS's admin "Activate" for the addon: the module's own activate() function, WHMCS's
     * persistence (Addon::activate) and the cached hooks list WHMCS uses to load hooks.php.
     * (The real admin controller needs a login and is therefore not driven here.)
     */
    public static function activateAddon(): array
    {
        $a = new \WHMCS\Module\Addon();
        $a->load('mdbillingsuite_whmcs');
        $res = $a->call('activate');
        if (($res['status'] ?? '') === 'success') {
            if (!Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->where('setting', 'version')->exists()) {
                $a->activate();                       // WHMCS persistence: once, like the real admin action
            }
            \WHMCS\Config\Setting::setValue('ActiveAddonModules', 'mdbillingsuite_whmcs');
            \WHMCS\Config\Setting::setValue('AddonModulesHooks', 'mdbillingsuite_whmcs');
        }
        \MdBillingSuite\QuickPay\Settings::flush();
        return (array) $res;
    }

    /** Emulates admin "Deactivate": honours the module's refusal, otherwise removes WHMCS's settings rows. */
    public static function deactivateAddon(): array
    {
        $a = new \WHMCS\Module\Addon();
        $a->load('mdbillingsuite_whmcs');
        $res = $a->call('deactivate');
        if (($res['status'] ?? '') === 'success') {
            Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->delete();
            \WHMCS\Config\Setting::setValue('ActiveAddonModules', '');
            \WHMCS\Config\Setting::setValue('AddonModulesHooks', '');
        }
        \MdBillingSuite\QuickPay\Settings::flush();
        return (array) $res;
    }

    /** Reset the module's own tables between scenarios (test data only). */
    public static function resetModuleData(): void
    {
        foreach (['mod_md_quickpay_links', 'mod_md_quickpay_payments', 'mod_md_quickpay_tokens', 'mod_md_quickpay_hits'] as $t) {
            Capsule::table($t)->delete();
        }
    }

    public static function setSetting(string $name, string $value): void
    {
        if ($name === 'enabled') { // MD Billing Suite: the on/off switch is the feature state, not an addon field
            \MdBillingSuite\Core\Kv::set('state:quick_pay', $value === 'on' ? 'enabled' : 'disabled');
            return;
        }
        $exists = Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->where('setting', $name)->exists();
        if ($exists) {
            Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->where('setting', $name)->update(['value' => $value]);
        } else {
            Capsule::table('tbladdonmodules')->insert(['module' => 'mdbillingsuite_whmcs', 'setting' => $name, 'value' => $value]);
        }
        \MdBillingSuite\QuickPay\Settings::flush();
    }
}
