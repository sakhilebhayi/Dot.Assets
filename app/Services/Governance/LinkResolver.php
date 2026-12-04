<?php

declare(strict_types=1);

namespace App\Services\Governance;

use App\Models\Asset;
use App\Models\Problem;
use App\Models\SupportCall;
use App\Models\User;
use App\Services\Access\AccessResolver;
use Illuminate\Database\Eloquent\Builder;

/**
 * Turns what a person typed (asset numbers or barcodes, call and problem references, separated by spaces, commas or new lines) into ids, only for what they may
 * see, and names what was not found so the form can say so.
 */
class LinkResolver
{
    public function __construct(private readonly AccessResolver $access) {}

    /** @return array{0: list<int>, 1: list<string>} the asset ids and the codes that matched nothing the person can see */
    public function assets(string $text, User $user): array
    {
        $codes = $this->codes($text);

        if ($codes === []) {
            return [[], []];
        }

        $found = $this->access->limitAssets(Asset::query()->where(fn (Builder $q) => $q->whereIn('assets.asset_number', $codes)->orWhereIn('assets.barcode', $codes)), $user)->get(['assets.id', 'assets.asset_number', 'assets.barcode']);
        $matched = $found->flatMap(fn (Asset $a) => [$a->asset_number, $a->barcode])->filter()->all();

        return [$found->pluck('id')->map(fn ($id) => (int) $id)->all(), array_values(array_filter($codes, fn (string $c) => ! in_array($c, $matched, true)))];
    }

    /** @return array{0: list<int>, 1: list<string>} */
    public function calls(string $text): array
    {
        return $this->references(SupportCall::query(), $text);
    }

    /** @return array{0: list<int>, 1: list<string>} */
    public function problems(string $text): array
    {
        return $this->references(Problem::query(), $text);
    }

    /** @param  list<int>  $ids */
    public function numbers(array $ids, User $user): string
    {
        return $ids === [] ? '' : $this->access->limitAssets(Asset::query()->whereIn('assets.id', $ids), $user)->orderBy('assets.asset_number')->pluck('assets.asset_number')->implode("\n");
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return array{0: list<int>, 1: list<string>}
     */
    private function references(Builder $query, string $text): array
    {
        $codes = array_map('strtoupper', $this->codes($text));

        if ($codes === []) {
            return [[], []];
        }

        $found = $query->whereIn('reference', $codes)->get(['id', 'reference']);

        return [$found->pluck('id')->map(fn ($id) => (int) $id)->all(), array_values(array_diff($codes, $found->pluck('reference')->all()))];
    }

    /** @return list<string> */
    private function codes(string $text): array
    {
        return collect(preg_split('/[\s,;]+/', $text) ?: [])->map(fn ($c) => trim((string) $c))->filter()->unique()->take(50)->values()->all();
    }
}
