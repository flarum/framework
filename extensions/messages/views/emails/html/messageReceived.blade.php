@php
/** @var \Flarum\Messages\Notification\MessageReceivedBlueprint $blueprint */
@endphp

<x-mail::html.notification>
    <x-slot:body>
        {!! $formatter->convert($translator->trans('flarum-messages.email.message_received.html.body', [
            '{user_display_name}' => $blueprint->message->user->display_name ?? $translator->trans('core.lib.username.deleted_text'),
            '{url}' => $url->to('forum')->route('messages.dialog', ['id' => $blueprint->message->dialog_id, 'near' => $blueprint->message->number])
        ])) !!}
    </x-slot:body>

    <x-slot:preview>
        {!! $blueprint->message->formatContentFor($user) !!}
    </x-slot:preview>
</x-mail::html.notification>
