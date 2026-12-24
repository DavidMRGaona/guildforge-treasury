<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use Modules\Treasury\Application\DTOs\StatementFileDTO;
use Modules\Treasury\Application\DTOs\StatementPreviewDTO;
use Modules\Treasury\Application\Services\StatementImportServiceInterface;
use Modules\Treasury\Domain\ValueObjects\StatementColumns;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;

/**
 * Statements of a bank that does not exist, imported through the module's own service
 */
trait ImportsStatements
{
    use BuildsNorma43;

    protected const string IBAN = 'ES9121000418450200051332';

    /** Another one that is right, of nobody */
    protected const string OTHER_IBAN = 'ES7921000813610123456789';

    /** @var list<string> */
    private array $statementFiles = [];

    protected function forgetStatementFiles(): void
    {
        array_map(static fn (string $path): bool => ! is_file($path) || unlink($path), $this->statementFiles);
    }

    protected function fileWith(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'treasury-statement-');
        file_put_contents($path, $contents);

        return $this->statementFiles[] = $path;
    }

    /**
     * A sheet as a bank gives it, with its holder above the table
     *
     * @param  list<list<string>>  $rows
     * @param  list<string>  $header
     */
    protected function csv(array $rows, array $header = ['Fecha', 'Concepto', 'Importe', 'Saldo'], string $above = 'Titular;Asociación de ejemplo'): string
    {
        return implode("\r\n", [$above, implode(';', $header), ...array_map(static fn (array $row): string => implode(';', $row), $rows)]);
    }

    protected function columns(): StatementColumns
    {
        return StatementColumns::fromArray(['day' => ['Fecha'], 'text' => ['Concepto'], 'amount' => ['Importe'], 'balance' => ['Saldo']]);
    }

    /**
     * @param  list<int>  $others
     */
    protected function importFile(string $accountId, string $contents, ?StatementColumns $columns = null, ?int $fileAccount = null, array $others = [], ?string $actorId = null): StatementPreviewDTO
    {
        return app(StatementImportServiceInterface::class)->import(new StatementFileDTO($accountId, $this->fileWith($contents), $columns, $fileAccount, $others), $actorId);
    }

    /**
     * What waits of an account, or was discarded: «2026-03-02 3000 CUOTA», by day and place
     *
     * @return list<string>
     */
    protected function linesOf(string $accountId): array
    {
        return array_values(TreasuryStatementLineModel::query()->where('account_id', $accountId)->orderBy('occurred_on')->orderBy('import_id')->orderBy('position')->get()
            ->map(static fn (TreasuryStatementLineModel $line): string => $line->occurred_on->format('Y-m-d').' '.$line->amount_cents.' '.$line->text)
            ->all());
    }
}
