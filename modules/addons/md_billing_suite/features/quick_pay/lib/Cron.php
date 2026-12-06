<?php
/**
 * MD Quick Pay — lightweight background reconciliation (AfterCronJob / DailyCronJob / admin button).
 *
 * Works on a small, indexed batch with a time budget; never scans historic links.
 * Runs regardless of the "enabled" switch so previously issued links keep being reconciled.
 */

namespace MdBillingSuite\QuickPay;

use WHMCS\Database\Capsule;

if (!defined('MDBS_QP_LIB')) {
    die('This file cannot be accessed directly');
}

final class Cron
{
    private const LINKS = 'mod_md_quickpay_links';

    /** @return array<string,int> counters of what was done */
    public static function run(int $maxItems = 10, int $budgetSeconds = 15): array
    {
        $stats = ['cancelled' => 0, 'refreshed' => 0, 'uncertain' => 0, 'orphans' => 0, 'payments' => 0, 'errors' => 0];
        if (!Settings::isInstalled() || !Capsule::schema()->hasTable(self::LINKS)) {
            return $stats;
        }
        $creds = Services::gatewayConfig()->credentials();
        if ($creds === null) {
            return $stats; // Razorpay disabled/unavailable: fail gracefully, retry next run
        }
        $client = new RazorpayClient(Services::transport(), $creds);
        $env = $creds->env();
        $deadline = microtime(true) + $budgetSeconds;
        $budget = static function () use (&$maxItems, $deadline): bool {
            return $maxItems > 0 && microtime(true) < $deadline;
        };
        $now = LinkService::ts();
        $due = static function ($q) use ($now) {
            return $q->where(function ($w) use ($now) {
                $w->whereNull('next_check_at')->orWhere('next_check_at', '<=', $now);
            });
        };
        // Reserved quotas so a backlog of routine checks can never starve money-related work.
        // Unused quota flows to the routine live-link refresh, which runs last.
        $total = $maxItems;
        $quota = [
            'cancel' => max(1, (int) ceil($total * 0.4)),
            'uncertain' => max(1, (int) ceil($total * 0.2)),
            'orphan' => max(2, (int) ceil($total * 0.1)),
            'payments' => max(1, (int) ceil($total * 0.2)),
        ];

        // 1. Obsolete links waiting to be cancelled at Razorpay (queued by hooks).
        foreach ($due(Capsule::table(self::LINKS)->where('status', 'cancel_pending')->where('env', $env))->orderBy('id')->limit(min($maxItems, $quota['cancel']))->get() as $link) {
            if (!$budget()) {
                break;
            }
            $maxItems--;
            self::guard($stats, function () use ($link, $client, &$stats) {
                LinkService::cancelNow($link, $client);
                $stats['cancelled']++;
            });
        }
        // 2. Creates whose outcome was ambiguous.
        foreach ($due(Capsule::table(self::LINKS)->whereIn('status', ['uncertain', 'creating'])->where('env', $env))->orderBy('id')->limit(min($maxItems, $quota['uncertain']))->get() as $link) {
            if (!$budget()) {
                break;
            }
            $maxItems--;
            self::guard($stats, function () use ($link, $client, &$stats) {
                if ($link->status !== 'creating' || (Services::now() - strtotime((string) $link->created_at)) >= 300) {
                    LinkService::resolveUncertain($link, $client);
                }
                $stats['uncertain']++;
            });
        }
        // 3. Closed-but-possibly-orphaned creates: look a few more times, then stop.
        foreach ($due(Capsule::table(self::LINKS)->where('recon_status', 'orphan_watch')->where('env', $env))->orderBy('id')->limit(min($maxItems, $quota['orphan']))->get() as $link) {
            if (!$budget()) {
                break;
            }
            $maxItems--;
            self::guard($stats, function () use ($link, $client, &$stats) {
                $res = $client->findLinkByReference((string) $link->reference_id);
                if (!$res->ok()) {
                    return;
                }
                foreach ((array) ($res->data['payment_links'] ?? []) as $cand) {
                    if (is_array($cand) && (string) ($cand['reference_id'] ?? '') === (string) $link->reference_id) {
                        LinkService::adoptOrphan($link, $cand);
                        $stats['orphans']++;
                        return;
                    }
                }
                $attempts = (int) $link->check_attempts + 1;
                Capsule::table(self::LINKS)->where('id', $link->id)->update($attempts >= 5
                    ? ['recon_status' => 'orphan_closed', 'next_check_at' => null, 'check_attempts' => $attempts]
                    : ['check_attempts' => $attempts, 'next_check_at' => LinkService::ts(Services::now() + 21600)]);
            });
        }
        // 4. Ledger rows interrupted mid-processing (crash between AddInvoicePayment and ledger update).
        $cut = LinkService::ts(Services::now() - 300);
        foreach (Capsule::table('mod_md_quickpay_payments')->where('state', 'processing')->where('updated_at', '<', $cut)->orderBy('id')->limit(min($maxItems, $quota['payments']))->get() as $row) {
            if (!$budget()) {
                break;
            }
            $maxItems--;
            self::guard($stats, function () use ($row, &$stats) {
                PaymentProcessor::reprocess((int) $row->id);
                $stats['payments']++;
            });
        }
        // 5. Live links whose backoff is due: catch missed webhooks, expiry and cancellation (gets all remaining budget).
        foreach ($due(Capsule::table(self::LINKS)->whereIn('status', ['created', 'partially_paid'])->where('active', 1)->where('env', $env))->orderBy('next_check_at')->limit(max($maxItems, 0))->get() as $link) {
            if (!$budget()) {
                break;
            }
            $maxItems--;
            self::guard($stats, function () use ($link, $client, &$stats) {
                $fresh = LinkService::refresh($link, $client);     // payments first: money beats housekeeping
                if (in_array($fresh->status, ['created', 'partially_paid'], true) && LinkService::reviewObsolescence($fresh)) {
                    LinkService::cancelNow(LinkService::get((int) $fresh->id), $client);
                    $stats['cancelled']++;
                }
                $stats['refreshed']++;
            });
        }
        return $stats;
    }

    private static function guard(array &$stats, callable $fn): void
    {
        try {
            $fn();
        } catch (RetryLater | LockTimeout $e) {
            $stats['errors']++; // transient; next run retries with backoff
        } catch (\Throwable $e) {
            $stats['errors']++;
            Log::activity('Cron task failed: ' . get_class($e));
        }
    }

    public static function daily(): void
    {
        if (Settings::isInstalled()) {
            RateLimiter::purge();
        }
    }

    /** Manual per-link recheck (admin). */
    public static function recheckLink(int $linkId): string
    {
        $link = LinkService::get($linkId);
        $client = Services::client();
        if (!$link || !$client) {
            return 'unavailable';
        }
        try {
            if ($link->status === 'cancel_pending') {
                $link = LinkService::cancelNow($link, $client);
            } elseif ($link->status === 'uncertain') {
                $link = LinkService::resolveUncertain($link, $client);
            } elseif ($link->rzp_link_id !== null) {
                $link = LinkService::refresh($link, $client);
            }
            return (string) ($link->status ?? 'unknown');
        } catch (RetryLater | LockTimeout $e) {
            return 'retry_later';
        }
    }
}
