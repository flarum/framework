<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Notification;

use Flarum\Database\AbstractModel;
use Flarum\Locale\TranslatorInterface;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\AboutPostInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;

class PostMentionedBlueprint implements BlueprintInterface, AlertableInterface, MailableInterface, AboutPostInterface
{
    public function __construct(
        public Post $post,
        public Post $reply
    ) {
    }

    public function getSubject(): ?AbstractModel
    {
        return $this->post;
    }

    public function getFromUser(): ?User
    {
        return $this->reply->user;
    }

    public function getData(): array
    {
        return [
            'replyNumber' => (int) $this->reply->number,
            'discussionId' => (int) $this->reply->discussion_id,
        ];
    }

    public function getEmailViews(): array
    {
        return [
            'text' => 'flarum-mentions::emails.plain.postMentioned',
            'html' => 'flarum-mentions::emails.html.postMentioned',
        ];
    }

    public function getEmailSubject(TranslatorInterface $translator): string
    {
        return $translator->trans('flarum-mentions.email.post_mentioned.subject', [
            '{replier_display_name}' => $this->reply->user->display_name,
            '{title}' => $this->post->discussion->title
        ]);
    }

    public static function getType(): string
    {
        return 'postMentioned';
    }

    public static function getSubjectModel(): string
    {
        return Post::class;
    }

    /**
     * The reply, not the subject: that is the user's own post.
     */
    public static function matchPost(Builder $posts): void
    {
        $grammar = $posts->getGrammar();
        $discussionId = Notification::dataInteger('discussionId')->getValue($grammar);

        // Notifications from before discussionId was in the data are about a
        // reply in the mentioned post's discussion.
        $mentioned = $posts->newQuery()
            ->select('mentioned.discussion_id')
            ->from('posts as mentioned')
            ->whereColumn('mentioned.id', 'notifications.subject_id')
            ->toSql();

        $posts
            ->where('posts.number', Notification::dataInteger('replyNumber'))
            // One equality rather than an OR, which couldn't use the index.
            ->where('posts.discussion_id', new Expression("coalesce($discussionId, ($mentioned))"));
    }
}
