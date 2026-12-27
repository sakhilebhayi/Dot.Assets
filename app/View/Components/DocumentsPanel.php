<?php

declare(strict_types=1);

namespace App\View\Components;

use App\Models\RegisterDocument;
use App\Services\Documents\Documents;
use App\Services\Documents\DocumentSubjects;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\View\Component;
use Illuminate\View\View;

/** The documents of one thing, with a form to add one, for the thing's own page. It shows nothing to a person who does not hold the document permission. */
class DocumentsPanel extends Component
{
    public string $type;

    /** @var Collection<int, RegisterDocument> */
    public Collection $documents;

    public bool $canView;

    public bool $canUpload;

    public function __construct(public Model $subject)
    {
        $user = request()->user();
        $this->type = (string) DocumentSubjects::typeOf($subject);
        $this->canView = $user !== null && $this->type !== '' && $user->can('viewAny', RegisterDocument::class) && DocumentSubjects::canSee($user, $this->type, $subject);
        $this->canUpload = $this->canView && $user->can('upload', RegisterDocument::class);
        $this->documents = $this->canView ? app(Documents::class)->current($this->type, (int) $subject->getKey()) : new Collection;
    }

    public static function count(Model $subject): int
    {
        $type = DocumentSubjects::typeOf($subject);

        return $type === null ? 0 : app(Documents::class)->current($type, (int) $subject->getKey())->count();
    }

    public function render(): View
    {
        return view('components.documents-panel');
    }
}
