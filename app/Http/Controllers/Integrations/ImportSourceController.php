<?php

declare(strict_types=1);

namespace App\Http\Controllers\Integrations;

use App\Enums\ImportKind;
use App\Http\Controllers\Controller;
use App\Models\ImportMappingTemplate;
use App\Models\ImportSource;
use App\Models\ImportSourceRun;
use App\Services\Integrations\ImportSources;
use App\Services\Integrations\PhpseclibSftp;
use App\Services\Integrations\ScheduledImports;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Scheduled import sources (SFTP and https exports): set one up, switch it on, run it now, read what it fetched. A fetched file still needs a person to submit it and a second to approve it. */
class ImportSourceController extends Controller
{
    private const RULES = [
        'name' => ['required', 'string', 'max:120'], 'driver' => ['required', 'in:sftp,https'], 'kind' => ['required', 'string', 'max:40'], 'template_id' => ['nullable', 'integer'],
        'frequency' => ['required', 'in:daily,weekly,monthly'], 'host' => ['nullable', 'string', 'max:190'], 'port' => ['nullable', 'integer'], 'username' => ['nullable', 'string', 'max:80'],
        'auth' => ['nullable', 'in:password,key,bearer,none'], 'secret' => ['nullable', 'string', 'max:8000'], 'host_key' => ['nullable', 'string', 'max:80'],
        'remote_path' => ['nullable', 'string', 'max:300'], 'url' => ['nullable', 'string', 'max:500'],
    ];

    public function __construct(private readonly ImportSources $sources, private readonly ScheduledImports $runner) {}

    public function index(Request $request): View
    {
        return view('integrations.sources.index', ['sources' => ImportSource::query()->orderBy('name')->get(), 'manage' => $request->user()->can('integrations-manage'), ...$this->form()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $source = $this->sources->save($request->user(), $request->validate(self::RULES));

        return redirect()->route('sources.show', $source)->with('status', 'The source is saved and is OFF. Check the details, then switch it on.');
    }

    public function show(Request $request, ImportSource $source): View
    {
        return view('integrations.sources.show', ['source' => $source, 'runs' => ImportSourceRun::query()->where('source_id', $source->getKey())->orderByDesc('id')->limit(30)->get(), 'manage' => $request->user()->can('integrations-manage'), ...$this->form()]);
    }

    public function update(Request $request, ImportSource $source): RedirectResponse
    {
        $this->sources->save($request->user(), $request->validate(self::RULES), $source);

        return redirect()->route('sources.show', $source)->with('status', 'Saved.');
    }

    public function run(Request $request, ImportSource $source): RedirectResponse
    {
        $run = $this->runner->run($source);

        return redirect()->route('sources.show', $source)->with('status', ucfirst(str_replace('_', ' ', $run->status)).': '.$run->message);
    }

    public function activate(Request $request, ImportSource $source): RedirectResponse
    {
        $this->sources->setActive($request->user(), $source, true);

        return redirect()->route('sources.show', $source)->with('status', 'The source is on. It runs '.ImportSources::FREQUENCIES[$source->frequency].', as you.');
    }

    public function deactivate(Request $request, ImportSource $source): RedirectResponse
    {
        $this->sources->setActive($request->user(), $source, false);

        return redirect()->route('sources.show', $source)->with('status', 'The source is off.');
    }

    public function destroy(Request $request, ImportSource $source): RedirectResponse
    {
        $this->sources->delete($request->user(), $source);

        return redirect()->route('sources.index')->with('status', 'The source is removed.');
    }

    /** @return array<string, mixed> */
    private function form(): array
    {
        return [
            'kinds' => collect(ImportKind::cases())->mapWithKeys(fn (ImportKind $k) => [$k->value => $k->label()])->all(), 'frequencies' => ImportSources::FREQUENCIES,
            'templates' => ImportMappingTemplate::query()->orderBy('kind')->orderBy('name')->get()->mapWithKeys(fn ($t) => [$t->id => $t->kind->label().': '.$t->name])->all(), 'sftpInstalled' => PhpseclibSftp::installed(),
        ];
    }
}
