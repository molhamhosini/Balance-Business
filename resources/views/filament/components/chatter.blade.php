@php($rec = $getRecord())
@livewire(\App\Livewire\RecordChatter::class, ['type' => $rec::class, 'recordId' => $rec->getKey()], key('chatter-'.$rec::class.'-'.$rec->getKey()))
