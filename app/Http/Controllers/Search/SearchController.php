<?php

declare(strict_types=1);

namespace App\Http\Controllers\Search;

use App\Http\Controllers\Controller;
use App\Services\Search\GlobalSearch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The search page (spec section 41). A term that names exactly one asset opens it straight away, so a typed or scanned asset number is one step. */
class SearchController extends Controller
{
    public function __construct(private readonly GlobalSearch $search) {}

    public function index(Request $request): View|RedirectResponse
    {
        $term = GlobalSearch::clean((string) $request->query('q', ''));
        $groups = [];
        $short = $term !== '' && mb_strlen($term) < GlobalSearch::MIN;

        if ($term !== '' && ! $short) {
            if ($request->boolean('go', true) && ($asset = $this->search->exactAsset($request->user(), $term)) !== null) {
                return redirect()->route('assets.show', $asset);
            }

            $groups = $this->search->run($request->user(), $term);
        }

        return view('search.index', ['q' => $term, 'groups' => $groups, 'short' => $short, 'min' => GlobalSearch::MIN]);
    }
}
