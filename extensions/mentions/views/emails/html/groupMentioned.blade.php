<x-mail::html.notification>
    <x-slot:body>
        {!! $formatter->convert($translator->trans('flarum-mentions.email.group_mentioned.html.body', [
            '{mentioner_display_name}' => $blueprint->post->user->display_name,
            '{title}' => $blueprint->post->discussion->title,
            '{url}' => $url->to('forum')->route('discussion', ['id' => $blueprint->post->discussion_id, 'near' => $blueprint->post->number])
        ])) !!}
    </x-slot:body>

    <x-slot:preview>
        {!! $blueprint->post->formatContentFor($user) !!}
    </x-slot:preview>
</x-mail::html.notification>
