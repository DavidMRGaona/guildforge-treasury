<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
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
        $this->write($subject->isAccount() ? 'Devuelto a '.$person->name() : 'Factura de '.$person->email.' pagada');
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
        $subject = $this->accountCalled('Ana García');
        $this->write('Devuelto a ANA GARCIA por la cena de Luis Pérez');

        $export = $this->personalDataSource()->exportFor($subject);
        $erasure = DB::transaction(fn () => $this->personalDataSource()->eraseFor($subject));

        $this->assertTrue($export->needsReview);
        $this->assertSame(['Aviso'], array_keys($export->records[0]->fields));
        $this->assertStringNotContainsString('Luis', json_encode([$export->data, $export->records], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->assertTrue($erasure->needsReview);
        $this->assertSame('2026-07-15', $erasure->retainedUntil?->format('Y-m-d'));
        $this->assertDatabaseHas('treasury_entries', ['concept' => 'Devuelto a ANA GARCIA por la cena de Luis Pérez']);
    }

    /** Everybody chooses their public name: another one must not tell where the treasury says it, nor how often */
    public function test_the_answer_is_the_same_wherever_it_is_and_however_often(): void
    {
        $subject = $this->accountCalled('Ana García');
        $this->write('Devuelto a Ana García');
        $once = [$this->personalDataSource()->exportFor($subject), $this->personalDataSource()->eraseFor($subject)];
        $this->write('Otra vez a Ana García');
        $this->anActivity('Fiesta de Ana García');

        $this->assertEquals($once, [$this->personalDataSource()->exportFor($subject), $this->personalDataSource()->eraseFor($subject)]);
    }

    public function test_a_name_as_long_as_an_account_may_have_is_looked_for(): void
    {
        $name = trim(str_repeat('Ana García ', 23));
        $this->write('Devuelto a otra persona');

        $this->assertGreaterThan(200, mb_strlen($name));
        $this->assertTrue($this->personalDataSource()->exportFor($this->accountCalled($name))->isEmpty());
    }

    public function test_the_name_of_the_account_is_looked_for_too(): void
    {
        $this->write('Devuelto a Ana García');

        $this->assertFalse($this->personalDataSource()->exportFor($this->accountCalled('Anita', 'Ana García'))->isEmpty());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function tooLittle(): array
    {
        return [
            'one word, of too many people' => ['Ana', 'Devuelto a Ana'],
            'another surname' => ['Ana García', 'Devuelto a Ana Gómez'],
        ];
    }

    #[DataProvider('tooLittle')]
    public function test_a_name_that_tells_nobody_apart_is_not_looked_for(string $name, string $concept): void
    {
        $this->write($concept);

        $this->assertTrue($this->personalDataSource()->exportFor($this->accountCalled($name))->isEmpty());
        $this->assertSame(PersonalDataErasureOutcome::Erased, $this->personalDataSource()->eraseFor($this->accountCalled($name))->outcome);
    }

    public function test_an_address_nobody_verified_is_not_looked_for(): void
    {
        $this->write('Factura de ana@example.org');
        $user = UserModel::factory()->create(['name' => 'Ana', 'display_name' => 'Ana', 'email' => 'ana@example.org', 'email_verified_at' => null]);

        $this->assertTrue($this->personalDataSource()->exportFor(PersonalDataSubject::forAccount((string) $user->id))->isEmpty());
        $this->assertFalse($this->personalDataSource()->exportFor(PersonalDataSubject::forAccount((string) $user->id, 'ana@example.org'))->isEmpty());
    }

    public function test_the_name_left_in_anonymized_accounts_is_not_looked_for(): void
    {
        $this->write('Devuelto a Persona anónima');
        $user = UserModel::factory()->create(['name' => 'Persona anónima', 'display_name' => null]);
        $user->forceFill(['anonymized_at' => now()])->save();

        $this->assertTrue($this->personalDataSource()->exportFor(PersonalDataSubject::forAccount((string) $user->id))->isEmpty());
    }

    private function accountCalled(string $publicName, ?string $name = null): PersonalDataSubject
    {
        return PersonalDataSubject::forAccount((string) UserModel::factory()->create(['name' => $name ?? $publicName, 'display_name' => $publicName])->id);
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
