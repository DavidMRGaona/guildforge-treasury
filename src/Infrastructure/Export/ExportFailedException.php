<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Export;

use RuntimeException;
use Throwable;

/**
 * What is reported when an export fails: which exceptions there were and where, never what they said
 * nor themselves. The words of a query name what somebody searched for, and those of a file its path.
 * It says it comes from the line of the module that failed, so each failure is told apart from others.
 */
final class ExportFailedException extends RuntimeException
{
    public function __construct(Throwable $cause)
    {
        $told = [];

        for ($exception = $cause; $exception instanceof Throwable; $exception = $exception->getPrevious()) {
            $told[] = sprintf('%s in %s:%d', $exception::class, basename($exception->getFile()), $exception->getLine());
        }

        parent::__construct('An export failed: '.implode(', after ', $told));

        [$this->file, $this->line] = $this->whereInTheModule($cause) ?? [$cause->getFile(), $cause->getLine()];
    }

    /**
     * @return array{string, int}|null
     */
    private function whereInTheModule(Throwable $cause): ?array
    {
        $module = dirname(__DIR__, 3).DIRECTORY_SEPARATOR;

        foreach ([['file' => $cause->getFile(), 'line' => $cause->getLine()], ...$cause->getTrace()] as $frame) {
            $file = $frame['file'] ?? '';

            if (str_starts_with($file, $module)) {
                return [$file, $frame['line'] ?? 0];
            }
        }

        return null;
    }
}
