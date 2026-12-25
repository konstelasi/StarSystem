<?php

namespace App\Activity;

use App\Models\Activity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Throwable;

/**
 * The filters of the Activity page, read from the address. One that makes
 * no sense is ignored instead of refused, because it comes from a link and
 * there is nothing to correct.
 */
final class ActivityFilters
{
    private function __construct(
        public readonly ?int $person,
        public readonly ?string $group,
        public readonly ?CarbonImmutable $from,
        public readonly ?CarbonImmutable $to,
    ) {}

    public static function from(Request $request): self
    {
        $group = $request->query('group');

        return new self(
            person: $request->integer('person') ?: null,
            group: is_string($group) && array_key_exists($group, ActivityAction::groups()) ? $group : null,
            from: self::day($request->query('from')),
            to: self::day($request->query('to')),
        );
    }

    /**
     * The current site's rows that pass the filters.
     *
     * @return Builder<Activity>
     */
    public function query(): Builder
    {
        return Activity::query()
            ->when($this->person !== null, fn ($query) => $query->where('actor_id', $this->person))
            ->when($this->group !== null, fn ($query) => $query->whereIn('action', array_keys(ActivityAction::groups()[$this->group])))
            ->when($this->from !== null, fn ($query) => $query->where('created_at', '>=', $this->from->startOfDay()))
            ->when($this->to !== null, fn ($query) => $query->where('created_at', '<=', $this->to->endOfDay()));
    }

    /**
     * @return array{person: int|null, group: string|null, from: string|null, to: string|null}
     */
    public function toArray(): array
    {
        return [
            'person' => $this->person,
            'group' => $this->group,
            'from' => $this->from?->format('Y-m-d'),
            'to' => $this->to?->format('Y-m-d'),
        ];
    }

    private static function day(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            return null;
        }

        // PHP rolls 2026-13-45 over to a later real date, which isn't what was typed.
        return $day && $day->format('Y-m-d') === $value ? $day : null;
    }
}
