<?php

declare(strict_types=1);

namespace PakPay\PakPay\Console;

use Illuminate\Console\Command;
use PakPay\PakPay\PakPayManager;

/** php artisan pakpay:reconcile jazzcash --txn=T123 --txn=T124 (IPN-miss recovery) */
final class ReconcileCommand extends Command
{
    protected $signature = 'pakpay:reconcile {gateway?} {--txn=*} {--file=} {--order=} {--amount=} {--currency=PKR}';

    protected $description = 'Reconcile pending transactions with gateway status (IPN-miss recovery); paid results fire PaymentPaid once';

    public function handle(PakPayManager $manager): int
    {
        $txns = array_values(array_filter((array) $this->option('txn')));
        if ($this->option('file')) {
            foreach (file((string) $this->option('file'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $row = json_decode($line, true);
                $txns[] = is_array($row) ? (string) ($row['transaction_id'] ?? $row['txn'] ?? '') : trim(explode(',', $line)[0]);
            }
            $txns = array_values(array_filter($txns));
        }
        if ($txns === []) {
            $this->error('Give at least one --txn=ID or --file=path (one txn id per line, CSV first column, or JSON lines).');

            return self::FAILURE;
        }
        $gateway = $this->argument('gateway') ? (string) $this->argument('gateway') : null;
        $bad = 0;
        foreach ($txns as $txn) {
            try {
                $r = $manager->reconcileTransaction($gateway, (string) $txn,
                    $this->option('order') ? (string) $this->option('order') : null,
                    $this->option('amount') !== null && $this->option('amount') !== '' ? (int) $this->option('amount') : null,
                    (string) $this->option('currency'));
                $this->line("{$txn}: {$r->state}".($r->isDuplicate() ? ' (already announced)' : ''));
                if ($r->state === 'unknown') {
                    $bad++;
                }
            } catch (\Throwable $e) {
                $bad++;
                $this->error("{$txn}: ".$e->getMessage());
            }
        }

        return $bad === 0 ? self::SUCCESS : self::FAILURE;
    }
}
