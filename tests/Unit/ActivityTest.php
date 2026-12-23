<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\RecordLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActivityTest extends TestCase
{
    public function test_its_description_is_trimmed_and_blank_is_none(): void
    {
        $this->assertSame('Un fin de semana', $this->activity(['description' => "\u{00A0}Un fin de semana "])->description);
        $this->assertNull($this->activity(['description' => ' '])->description);
        $this->assertSame(1000, mb_strlen((string) $this->activity(['description' => str_repeat('ñ', 1000)])->description));
    }

    public function test_either_day_may_be_missing_and_it_may_last_one_day(): void
    {
        $day = new DateTimeImmutable('2027-03-05');

        $this->assertNull($this->activity(['startsOn' => $day])->endsOn);
        $this->assertNull($this->activity(['endsOn' => $day])->startsOn);
        $this->assertSame($day, $this->activity(['startsOn' => $day, 'endsOn' => $day])->endsOn);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function impossible(): array
    {
        return [
            'a long description' => [['description' => str_repeat('ñ', 1001)]],
            'over before it starts' => [['startsOn' => new DateTimeImmutable('2027-03-05'), 'endsOn' => new DateTimeImmutable('2027-03-04')]],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('impossible')]
    public function test_what_makes_no_sense_is_no_activity(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->activity($data);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function noLinks(): array
    {
        return [
            'no type' => [' ', '1'],
            'no id' => ['event', ''],
            'a long type' => [str_repeat('a', 101), '1'],
            'a long id' => ['event', str_repeat('1', 101)],
        ];
    }

    #[DataProvider('noLinks')]
    public function test_a_link_says_the_type_and_the_id(string $type, string $id): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RecordLink($type, $id);
    }

    public function test_what_changes_is_said(): void
    {
        $before = $this->activity(['startsOn' => new DateTimeImmutable('2027-03-05')]);
        $after = $this->activity(['name' => CatalogueName::fromString('Jornadas 2028'), 'description' => 'En marzo', 'link' => new RecordLink('event', '7')]);

        $this->assertEquals([
            new FieldChange('activity_name', 'Jornadas 2027', 'Jornadas 2028'),
            new FieldChange('description', null, 'En marzo'),
            new FieldChange('starts_on', '2027-03-05', null),
            new FieldChange('link', null, 'event/7'),
        ], $before->changesTo($after));
        $this->assertSame([], $before->changesTo($this->activity(['startsOn' => new DateTimeImmutable('2027-03-05')])));
        $this->assertEquals([new FieldChange('activity_name', 'Jornadas 2027', null), new FieldChange('starts_on', '2027-03-05', null)], $before->changesTo(null));
    }

    public function test_its_fingerprint_follows_all_that_is_changed(): void
    {
        $prints = array_map(fn (array $data): string => $this->activity($data)->fingerprint(), [
            [], ['name' => CatalogueName::fromString('Otra')], ['description' => 'x'], ['startsOn' => new DateTimeImmutable('2027-01-01')],
            ['endsOn' => new DateTimeImmutable('2027-01-01')], ['link' => new RecordLink('event', '7')], ['link' => new RecordLink('event', '8')], ['isArchived' => true],
        ]);

        $this->assertCount(count($prints), array_unique($prints));
        $this->assertSame($this->activity([])->fingerprint(), $this->activity(['id' => 'other'])->fingerprint());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function activity(array $data): Activity
    {
        return new Activity(...['id' => 'one', 'name' => CatalogueName::fromString('Jornadas 2027'), ...$data]);
    }
}
