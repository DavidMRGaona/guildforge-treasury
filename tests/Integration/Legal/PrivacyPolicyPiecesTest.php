<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration\Legal;

use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Domain\Legal\Enums\PolicyListSlot;
use Tests\Support\Legal\PrivacyPolicyPiecesTestCase;

final class PrivacyPolicyPiecesTest extends PrivacyPolicyPiecesTestCase
{
    protected ?string $moduleName = 'treasury';

    public function test_the_policy_is_written_with_the_text_of_the_module(): void
    {
        $policy = $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();

        $this->assertContains('treasury', $policy->ownTextModules);
        $this->assertNotContains('treasury', $policy->reserveModules);
        $this->assertNotContains('treasury', array_map(static fn ($gap): string => $gap->module, $policy->gaps));

        foreach (['Contabilidad de la asociación', 'Datos de la contabilidad', 'Movimientos del banco:', 'Quien concede una subvención', 'La contabilidad no cambia al darse de baja.', 'almacenamiento de los justificantes de la contabilidad'] as $said) {
            $this->assertStringContainsString($said, $policy->html);
        }
    }

    /**
     * No law gives the books a fixed number of years, and nothing deletes the entries on its own.
     */
    public function test_no_text_promises_a_number_of_years(): void
    {
        foreach ($this->policyPiecesTexts() as $text) {
            $this->assertDoesNotMatchRegularExpression('/\d+\s+(años?|meses|mes|días?)\b|Código de Comercio/iu', $text);
        }
    }

    /**
     * The history goes with the period of the internal records, which each site chooses.
     */
    public function test_the_history_says_the_period_the_site_has_chosen(): void
    {
        $history = array_values(array_filter(
            array_map(static fn ($line): string => $line->text, $this->policyPieces()->retention),
            static fn (string $line): bool => str_contains($line, 'Historial de la contabilidad'),
        ));

        $this->assertCount(1, $history);
        $this->assertStringContainsString('{{plazo_registros}}', $history[0]);
    }

    /**
     * The dialog to leave does not say it, so the policy is where people learn that the books may name them
     * and that they have to ask.
     */
    public function test_whoever_leaves_is_told_that_the_books_may_name_them_and_whom_to_ask(): void
    {
        $leaving = implode(' ', array_map(static fn ($line): string => $line->text, $this->policyPieces()->leaving));

        $this->assertStringContainsString('Puede seguir llevando su nombre', $leaving);
        $this->assertStringContainsString('escriba a la asociación', $leaving);
    }

    /**
     * The files of the vouchers are kept by a provider, which the core only names for the images.
     */
    public function test_the_provider_that_keeps_the_vouchers_is_named(): void
    {
        $said = [];

        foreach ($this->policyPieces()->listItems as $item) {
            $said[$item->slot->value][] = $item->text;
        }

        $this->assertSame(['almacenamiento de los justificantes de la contabilidad'], $said[PolicyListSlot::Processors->value] ?? []);
        $this->assertSame(['almacenamiento de los justificantes de la contabilidad'], $said[PolicyListSlot::OutsideEeaProviders->value] ?? []);
    }
}
