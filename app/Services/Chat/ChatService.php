<?php

namespace App\Services\Chat;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatRead;
use App\Models\Company;
use App\Models\RecordNote;
use App\Models\RecordNoteMention;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/** Internal chat between the users of the system: a room per company and private conversations. */
class ChatService
{
    public function companyRoom(Company $company): ChatConversation
    {
        return ChatConversation::firstOrCreate(['type' => 'company', 'company_id' => $company->id, 'user_a_id' => null, 'user_b_id' => null]);
    }

    public function direct(User $a, User $b): ChatConversation
    {
        if ($a->id === $b->id || ! $this->colleagues($a)->contains('id', $b->id)) {
            abort(403);
        }
        [$lo, $hi] = $a->id < $b->id ? [$a->id, $b->id] : [$b->id, $a->id];

        return ChatConversation::firstOrCreate(['type' => 'direct', 'company_id' => null, 'user_a_id' => $lo, 'user_b_id' => $hi]);
    }

    /** Active users who share at least one company with this user. */
    public function colleagues(User $me): Collection
    {
        $companies = $me->companies()->pluck('companies.id');

        return User::where('id', '!=', $me->id)->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
            ->whereHas('companies', fn ($q) => $q->whereIn('companies.id', $companies))->orderBy('name')->get();
    }

    public function canAccess(User $u, ChatConversation $c): bool
    {
        return $c->type === 'company'
            ? $u->companies()->whereKey($c->company_id)->exists()
            : in_array($u->id, [$c->user_a_id, $c->user_b_id], true);
    }

    /** The room of the company I am working in (all my companies when none) and my private conversations, newest activity first. */
    public function conversationsFor(User $me, ?Company $company = null): Collection
    {
        $companies = $company && $me->companies()->whereKey($company->id)->exists() ? collect([$company]) : $me->companies;
        $companyIds = $companies->pluck('id');
        foreach ($companies as $co) {
            $this->companyRoom($co);
        }

        return ChatConversation::with(['company', 'userA', 'userB'])
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('type', 'company')->whereIn('company_id', $companyIds))
                ->orWhere('user_a_id', $me->id)->orWhere('user_b_id', $me->id))
            ->orderByRaw("type = 'company' desc")->orderByDesc('last_message_at')->get();
    }

    public function send(User $u, ChatConversation $c, ?string $body, ?UploadedFile $file = null): ChatMessage
    {
        abort_unless($this->canAccess($u, $c), 403);
        $body = trim((string) $body);
        if ($body === '' && ! $file) {
            throw new \InvalidArgumentException('Empty message');
        }
        $data = ['user_id' => $u->id, 'body' => $body !== '' ? Str::limit($body, 5000, '') : null];
        if ($file) {
            $data['file_name'] = Str::limit($file->getClientOriginalName(), 200, '');
            $data['file_path'] = $file->store('chat/'.$c->id, 'local');
        }

        return DB::transaction(function () use ($c, $data, $u) {
            $m = $c->messages()->create($data);
            $c->forceFill(['last_message_at' => now()])->save();
            $this->markRead($u, $c, $m->id);

            return $m;
        });
    }

    public function markRead(User $u, ChatConversation $c, ?int $upTo = null): void
    {
        $upTo ??= (int) $c->messages()->max('id');
        $r = ChatRead::firstOrNew(['conversation_id' => $c->id, 'user_id' => $u->id]);
        if ($upTo > (int) $r->last_read_id) {
            $r->last_read_id = $upTo;
            $r->save();
        }
    }

    public function lastReadBy(User $u, ChatConversation $c): int
    {
        return (int) ChatRead::where('conversation_id', $c->id)->where('user_id', $u->id)->value('last_read_id');
    }

    /** Unread messages per conversation id (messages of others after my last read). */
    public function unread(User $me, ?Collection $conversations = null): array
    {
        $ids = ($conversations ?? $this->conversationsFor($me))->pluck('id');
        if ($ids->isEmpty()) {
            return [];
        }

        return ChatMessage::query()->whereIn('chat_messages.conversation_id', $ids)->where('chat_messages.user_id', '!=', $me->id)
            ->leftJoin('chat_reads as r', fn ($j) => $j->on('r.conversation_id', '=', 'chat_messages.conversation_id')->where('r.user_id', $me->id))
            ->whereRaw('chat_messages.id > coalesce(r.last_read_id, 0)')
            ->groupBy('chat_messages.conversation_id')->selectRaw('chat_messages.conversation_id as cid, count(*) as n')
            ->pluck('n', 'cid')->map(fn ($n) => (int) $n)->all();
    }

    public function unreadTotal(User $me, ?Company $company = null): int
    {
        return array_sum($this->unread($me, $this->conversationsFor($me, $company))) + $this->unreadMentions($me, $company)->count();
    }

    /** Documents whose page can carry notes (the activity section). */
    public const NOTABLE = [
        \App\Models\Invoice::class, \App\Models\Voucher::class, \App\Models\JournalEntry::class, \App\Models\Party::class,
        \App\Models\Item::class, \App\Models\StockDocument::class, \App\Models\Transfer::class, \App\Models\Asset::class,
    ];

    /** The document, when it is a supported type and the user works in its company. */
    public function notable(User $u, string $type, int $id): ?\Illuminate\Database\Eloquent\Model
    {
        if (! in_array($type, self::NOTABLE, true)) {
            return null;
        }
        $r = $type::find($id);

        return $r && $u->companies()->whereKey($r->company_id)->exists() ? $r : null;
    }

    /** Add a note to a document; "@Name" of a colleague notifies them. */
    public function addNote(User $u, \Illuminate\Database\Eloquent\Model $record, ?string $body, ?UploadedFile $file = null, ?string $url = null): RecordNote
    {
        abort_unless(in_array($record::class, self::NOTABLE, true) && $u->companies()->whereKey($record->company_id)->exists(), 403);
        $body = trim((string) $body);
        if ($body === '' && ! $file) {
            throw new \InvalidArgumentException('Empty note');
        }
        $data = ['company_id' => $record->company_id, 'user_id' => $u->id, 'body' => $body !== '' ? Str::limit($body, 5000, '') : null, 'url' => $url ? Str::limit($url, 500, '') : null];
        if ($file) {
            $data['file_name'] = Str::limit($file->getClientOriginalName(), 200, '');
            $data['file_path'] = $file->store('notes/'.$record->company_id, 'local');
        }

        return DB::transaction(function () use ($record, $data, $u, $body) {
            $note = new RecordNote($data);
            $note->notable()->associate($record);
            $note->save();
            foreach ($this->mentioned($u, $body, $record->company_id) as $who) {
                $note->mentions()->create(['user_id' => $who->id]);
            }

            return $note;
        });
    }

    /** Colleagues in the document's company named after an "@" (longest names first, so "Ali Hasan" wins over "Ali"). */
    public function mentioned(User $author, string $body, int $companyId): Collection
    {
        if (! str_contains($body, '@')) {
            return collect();
        }
        $people = User::where('id', '!=', $author->id)->whereHas('companies', fn ($q) => $q->whereKey($companyId))->get()
            ->sortByDesc(fn ($p) => mb_strlen($p->name));
        $found = collect();
        foreach ($people as $p) {
            foreach (array_filter([$p->name, $p->name_en]) as $name) {
                if (preg_match('/@'.preg_quote($name, '/').'(?![\p{L}\p{N}])/iu', $body)) {
                    $found->push($p);
                    $body = preg_replace('/@'.preg_quote($name, '/').'(?![\p{L}\p{N}])/iu', '', $body);
                    break;
                }
            }
        }

        return $found->unique('id')->values();
    }

    public function unreadMentions(User $me, ?Company $company = null)
    {
        return RecordNoteMention::with(['note.user', 'note.notable'])->where('user_id', $me->id)->whereNull('read_at')
            ->whereHas('note', fn ($q) => $q->when($company, fn ($q) => $q->where('company_id', $company->id)))->latest('id')->get();
    }

    public function markMentionsRead(User $me, \Illuminate\Database\Eloquent\Model $record): void
    {
        RecordNoteMention::where('user_id', $me->id)->whereNull('read_at')
            ->whereHas('note', fn ($q) => $q->where('notable_type', $record->getMorphClass())->where('notable_id', $record->getKey()))
            ->update(['read_at' => now()]);
    }

    /** Short name of a document for lists: its number or name. */
    public static function documentLabel(?\Illuminate\Database\Eloquent\Model $r): string
    {
        if (! $r) {
            return '—';
        }

        return (string) ($r->display_number ?? $r->number ?? $r->code ?? $r->name ?? ('#'.$r->getKey()));
    }

    /** Message text as safe HTML with links made clickable and line breaks kept. */
    public static function render(?string $body, iterable $names = []): HtmlString
    {
        $html = e((string) $body);
        $html = preg_replace('~(https?://[^\s<]+)~u', '<a href="$1" target="_blank" rel="noopener" class="bb-chat-link">$1</a>', $html);
        $names = collect($names)->filter()->map(fn ($n) => e($n))->sortByDesc(fn ($n) => mb_strlen($n))->values();
        $alt = $names->map(fn ($n) => preg_quote($n, '~'))->push('[\p{L}\p{N}_.\-]+')->join('|');
        $html = preg_replace('~(^|\s)(@(?:'.$alt.'))~u', '$1<span class="bb-mention">$2</span>', $html);

        return new HtmlString(nl2br($html));
    }
}
