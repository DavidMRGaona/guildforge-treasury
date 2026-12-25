<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Infrastructure\PersonalData\NamesPersonalDataSource;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

final class NamesPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    private bool $hasYear = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
    }

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(NamesPersonalDataSource::class);
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $this->write('Factura de '.$person->email.' pagada');
    }

    protected function storesDataOfEmailsWithoutAccount(): bool
    {
        return true;
    }

    protected function personalDataTables(): array
    {
        return ['treasury_entries', 'treasury_changes'];
    }

    /** Nothing is changed until somebody looks at it */
    protected function retainedPersonalDataColumns(): array
    {
        return ['treasury_entries' => ['concept'], 'treasury_changes' => ['changes']];
    }

    public function test_what_is_found_is_neither_handed_over_nor_changed(): void
    {
        $subject = $this->verified('ana@example.org');
        $this->write('Devuelto a ANA@example.org por la cena de Luis Pérez');

        $export = $this->personalDataSource()->exportFor($subject);
        $erasure = DB::transaction(fn () => $this->personalDataSource()->eraseFor($subject));

        $this->assertTrue($export->needsReview);
        $this->assertSame(['Aviso', 'Tu nombre'], array_keys($export->records[0]->fields));
        $this->assertStringNotContainsString('Luis', json_encode([$export->data, $export->records], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->assertTrue($erasure->needsReview);
        $this->assertSame('2026-07-15', $erasure->retainedUntil?->format('Y-m-d'));
        $this->assertDatabaseHas('treasury_entries', ['concept' => 'Devuelto a ANA@example.org por la cena de Luis Pérez']);
    }

    public function test_the_answer_is_the_same_wherever_it_is_and_however_often(): void
    {
        $subject = $this->verified('ana@example.org');
        $this->write('Devuelto a ana@example.org');
        $once = $this->answersTo($subject);
        $this->write('Otra vez a ana@example.org');
        $this->anActivity('Fiesta de ana@example.org');

        $this->assertEquals($once, $this->answersTo($subject));
    }

    /**
     * Everybody chooses their public name: no name must tell anything of what the treasury says
     *
     * @return array<string, array{string, string}>
     */
    public static function names(): array
    {
        return [
            'said' => ['Ana García', 'Ana García'],
            'said by the name of the account' => ['Anita', 'Ana García'],
            'a phrase' => ['Préstamo de Ana García', 'Ana'],
            'a tax number' => ['12345678 Z', 'Ana'],
            'the address of somebody else' => ['luis@example.org', 'Ana'],
            'not said' => ['Ana García multada', 'Luis Pérez'],
        ];
    }

    #[DataProvider('names')]
    public function test_a_name_changes_nothing_of_the_answer(string $publicName, string $name): void
    {
        $nobody = $this->answersTo($this->verified('nadie@example.org'));
        $this->write('Préstamo de Ana García, 12.345.678-Z, luis@example.org');

        $answers = $this->answersTo($this->verified('ana@example.org', $publicName, $name));

        $this->assertEquals($nobody, $answers);
        $this->assertFalse($answers[0]->needsReview);
        $this->assertStringContainsString('pídeselo a la administración', implode(' ', $answers[0]->records[0]->fields));
        $this->assertSame(PersonalDataErasureOutcome::Erased, $answers[1]->outcome);
    }

    public function test_an_address_nobody_verified_is_not_looked_for(): void
    {
        $this->write('Factura de ana@example.org');
        $id = (string) UserModel::factory()->create(['email' => 'ana@example.org', 'email_verified_at' => null])->id;

        $this->assertFalse($this->personalDataSource()->exportFor(PersonalDataSubject::forAccount($id))->needsReview);
        $this->assertTrue($this->personalDataSource()->exportFor(PersonalDataSubject::forAccount($id, 'ana@example.org'))->needsReview);
    }

    /** As it is when its time to change its mind ends */
    public function test_that_of_a_deactivated_account_is_looked_for(): void
    {
        $this->write('Factura de ana@example.org');
        $subject = $this->verified('ana@example.org');
        UserModel::query()->findOrFail($subject->userId())->delete();

        $this->assertTrue($this->app->make(PersonalDataReaderInterface::class)->previewErasure($subject)->isRead());
        $this->assertTrue($this->personalDataSource()->eraseFor($subject)->needsReview);
    }

    /** One that failed would fail everything else of that person too */
    public function test_an_address_almost_without_letters_is_looked_for(): void
    {
        $this->assertTrue($this->personalDataSource()->exportFor(PersonalDataSubject::forEmail('_@x'))->isEmpty());
        $this->write('Factura de _@x pagada');

        $this->assertTrue($this->personalDataSource()->exportFor(PersonalDataSubject::forEmail('_@x'))->needsReview);
    }

    /**
     * @return array{PersonalDataExportDTO, PersonalDataErasureDTO}
     */
    private function answersTo(PersonalDataSubject $subject): array
    {
        return [$this->personalDataSource()->exportFor($subject), $this->personalDataSource()->eraseFor($subject)];
    }

    private function verified(string $email, string $publicName = 'Ana', string $name = 'Ana'): PersonalDataSubject
    {
        return PersonalDataSubject::forAccount((string) UserModel::factory()->create(['name' => $name, 'display_name' => $publicName, 'email' => $email])->id, $email);
    }

    private function write(string $concept): void
    {
        if (! $this->hasYear) {
            $this->firstYear();
            $this->hasYear = true;
        }

        $this->anEntry(concept: $concept);
    }
}
