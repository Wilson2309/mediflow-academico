<?php

namespace App\Console\Commands;

use App\Services\PaymentLegacyInventory;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

final class AuditLegacyPayments extends Command
{
    protected $signature = 'payments:audit-legacy {--json : Emit aggregate counts as JSON.}';

    protected $description = 'Read-only global inventory of legacy Payment shape and integrity; no personal data or repairs.';

    public function handle(PaymentLegacyInventory $inventory): int
    {
        try {
            $counts = $inventory->counts();
        } catch (QueryException) {
            $this->error('No se pudo consultar el inventario de pagos. Verifica la conexión y el schema.');

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode($counts, JSON_THROW_ON_ERROR));
        } else {
            $rows = [];
            foreach ($counts as $metric => $count) {
                foreach (is_array($count) ? $count : ['' => $count] as $key => $value) {
                    $rows[] = [$metric.($key === '' ? '' : '.'.$key), $value];
                }
            }
            $this->table(['Métrica', 'Conteo'], $rows);
        }

        return self::SUCCESS;
    }
}
