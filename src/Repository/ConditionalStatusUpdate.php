<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Exception\BusinessRuleException;
use App\Support\Clock;
use BackedEnum;
use InvalidArgumentException;

/**
 * UPDATE de situação com "compare-and-set": só muda se o registro ainda estiver na situação de
 * origem. Se outra pessoa mudou antes, nada é gravado e o usuário recebe um aviso claro.
 * Usado pela máquina de estados do chamado e da OS.
 *
 * @property-read Database $db
 * @property-read Clock $clock
 */
trait ConditionalStatusUpdate
{
    /**
     * @param array<string, mixed> $extra colunas que mudam junto (precisam estar em $allowedColumns)
     * @param list<string> $allowedColumns lista fixa: nada de nome de coluna vindo de fora
     */
    private function updateStatus(
        string $table,
        int $id,
        BackedEnum $from,
        BackedEnum $to,
        array $extra,
        array $allowedColumns,
        string $staleMessage,
    ): void {
        $sets = ['status = ?', 'updated_at = ?'];
        $params = [$to->value, $this->clock->sql()];
        foreach ($extra as $column => $value) {
            if (!in_array($column, $allowedColumns, true)) {
                throw new InvalidArgumentException("Coluna não permitida: {$column}");
            }
            $sets[] = "{$column} = ?";
            $params[] = $value;
        }
        array_push($params, $id, $from->value);

        if ($this->db->execute("UPDATE {$table} SET " . implode(', ', $sets) . ' WHERE id = ? AND status = ?', $params) === 0) {
            throw new BusinessRuleException($staleMessage);
        }
    }
}
