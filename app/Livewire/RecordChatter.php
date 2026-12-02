<?php

namespace App\Livewire;

use App\Models\AuditLog;
use App\Models\RecordNote;
use App\Services\Chat\ChatService;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/** Activity of a document: notes people write (with files and @mentions) merged with its audit trail. */
class RecordChatter extends Component
{
    use WithFileUploads;

    #[Locked] public string $type;
    #[Locked] public int $recordId;
    #[Locked] public ?string $url = null;
    public string $body = '';
    public $upload = null;

    public function mount(string $type, int $recordId): void
    {
        $this->type = $type;
        $this->recordId = $recordId;
        $this->url = request()->url();
        abort_unless($r = $this->record(), 403);
        app(ChatService::class)->markMentionsRead(auth()->user(), $r);
    }

    protected function record()
    {
        return app(ChatService::class)->notable(auth()->user(), $this->type, $this->recordId);
    }

    public function send(): void
    {
        $this->validate(['body' => 'nullable|string|max:5000', 'upload' => 'nullable|file|max:10240']);
        $r = $this->record();
        if (! $r || (trim($this->body) === '' && ! $this->upload)) {
            return;
        }
        $note = app(ChatService::class)->addNote(auth()->user(), $r, $this->body, $this->upload, $this->url);
        $this->reset('body', 'upload');
        if ($n = $note->mentions()->count()) {
            \Filament\Notifications\Notification::make()->success()->title(__(':n colleague(s) notified.', ['n' => $n]))->send();
        }
    }

    public function render()
    {
        $r = $this->record();
        $items = collect();
        $people = collect();
        if ($r) {
            $notes = RecordNote::with('user')->where('notable_type', $r->getMorphClass())->where('notable_id', $r->getKey())->get()
                ->map(fn ($n) => ['kind' => 'note', 'at' => $n->created_at, 'id' => 'n'.$n->id, 'note' => $n]);
            $logs = AuditLog::with('user')->where('auditable_type', $r->getMorphClass())->where('auditable_id', $r->getKey())->get()
                ->map(fn ($l) => ['kind' => 'log', 'at' => $l->created_at, 'id' => 'l'.$l->id, 'log' => $l]);
            $items = $notes->concat($logs)->sortByDesc(fn ($i) => $i['at']->format('YmdHis').str_pad(substr($i['id'], 1), 10, '0', STR_PAD_LEFT))->values();
            $people = \App\Models\User::where('id', '!=', auth()->id())->whereHas('companies', fn ($q) => $q->whereKey($r->company_id))->orderBy('name')->pluck('name');
        }

        return view('livewire.record-chatter', ['items' => $items, 'people' => $people]);
    }
}
