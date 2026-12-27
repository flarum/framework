{{-- $userContent is already rendered, like the message preview in
     flarum/messages' email. --}}
{!! $formatter->convert($translator->trans($template, $parameters)) !!}
{!! $userContent !!}
