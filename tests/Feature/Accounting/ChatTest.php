<?php

namespace Tests\Feature\Accounting;

use App\Filament\Admin\Pages\Chat;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Chat\ChatService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

class ChatTest extends AccountingTestCase
{
    private function chat(): ChatService { return app(ChatService::class); }

    public function test_company_room_private_chat_unread_and_seen(): void
    {
        $chat = $this->chat();
        $room = $chat->companyRoom($this->company);
        $chat->send($this->chief, $room, 'صباح الخير');
        $this->assertSame(1, $chat->unreadTotal($this->accountant));
        $this->assertSame(0, $chat->unreadTotal($this->chief), 'own messages are read');

        $dm = $chat->direct($this->accountant, $this->chief);
        $this->assertSame($dm->id, $chat->direct($this->chief, $this->accountant)->id, 'one conversation per pair');
        $m = $chat->send($this->accountant, $dm, 'راجع الفاتورة https://example.test/x');
        $this->assertSame(1, $chat->unreadTotal($this->chief));
        $this->assertStringContainsString('<a href="https://example.test/x"', (string) ChatService::render($m->body));
        $this->assertStringNotContainsString('<b>', (string) ChatService::render('<b>x</b>'));

        // somebody outside the pair cannot read it; an outsider has no access to the room
        $this->assertFalse($chat->canAccess($this->entry, $dm));
        $outsider = User::factory()->create();
        $this->assertFalse($chat->canAccess($outsider, $room));

        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $page = Livewire::test(Chat::class, ['conversation' => $dm->id])->assertSee('راجع الفاتورة');
        $this->assertSame(0, $chat->unreadTotal($this->chief), 'opening it marks it read');
        $this->assertSame($m->id, $chat->lastReadBy($this->chief, $dm));

        $page->set('body', 'تمام')->call('send')->assertSet('body', '');
        $this->assertSame(2, $dm->messages()->count());
        Livewire::test(Chat::class, ['conversation' => $room->id])->assertSee('صباح الخير');
        $chat->send($this->accountant, $room, 'رسالة جديدة');
        $bell = Livewire::test(\App\Livewire\ChatBell::class)->assertSeeHtml('bb-chat-badge');
        \Filament\Facades\Filament::setTenant(null); // poll requests run without a tenant
        $bell->call('$refresh')->assertSee('1');
    }

    public function test_attachment_is_only_served_to_members(): void
    {
        Storage::fake('local');
        $dm = $this->chat()->direct($this->chief, $this->accountant);
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        Livewire::test(Chat::class, ['conversation' => $dm->id])
            ->set('upload', UploadedFile::fake()->image('receipt.jpg'))->call('send');
        $m = ChatMessage::sole();
        $this->assertSame('receipt.jpg', $m->file_name);
        $this->get(route('chat.file', $m))->assertOk();
        $this->actingAs($this->entry)->get(route('chat.file', $m))->assertForbidden();
    }
}
