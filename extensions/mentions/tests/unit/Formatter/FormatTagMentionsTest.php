<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Tests\unit\Formatter;

use Flarum\Http\SlugManager;
use Flarum\Locale\TranslatorInterface;
use Flarum\Mentions\Formatter\FormatTagMentions;
use Flarum\Testing\unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class FormatTagMentionsTest extends TestCase
{
    private const string MENTION = '<TAGMENTION id="1" slug="general" tagname="General">';

    #[Test]
    #[DataProvider('mentionsParsedBefore212')]
    public function the_character_a_mention_parsed_before_2_1_2_holds_is_moved_out_of_it(string $stored, string $repaired)
    {
        $formatter = new class($this->createStub(TranslatorInterface::class), $this->createStub(SlugManager::class)) extends FormatTagMentions {
            public function repair(string $xml): string
            {
                return $this->moveTextBeforeOutOfMentions($xml);
            }
        };

        $this->assertSame(
            str_replace('{m}', self::MENTION, $repaired),
            $formatter->repair(str_replace('{m}', self::MENTION, $stored))
        );
    }

    /**
     * Stored XML as 2.1.1 parsed it, with Markdown and BBCode as noted.
     */
    public static function mentionsParsedBefore212(): array
    {
        return [
            'a space' => ['<r><p>About{m} #general</TAGMENTION></p></r>', '<r><p>About {m}#general</TAGMENTION></p></r>'],
            'a bracket' => ['<r><p>See {m}(#general</TAGMENTION>)</p></r>', '<r><p>See ({m}#general</TAGMENTION>)</p></r>'],
            'an emoji' => ['<r><p>{m}&#127881;#general</TAGMENTION></p></r>', '<r><p>&#127881;{m}#general</TAGMENTION></p></r>'],
            'an ampersand' => ['<r><p>Tom{m}&amp;#general</TAGMENTION></p></r>', '<r><p>Tom&amp;{m}#general</TAGMENTION></p></r>'],
            'a hash' => ['<r><p>{m}##general</TAGMENTION></p></r>', '<r><p>#{m}#general</TAGMENTION></p></r>'],
            'a letter outside ASCII' => ['<r><p>中文{m}。#general</TAGMENTION></p></r>', '<r><p>中文。{m}#general</TAGMENTION></p></r>'],
            'a line break after text' => ["<r><p>Line one{m}\n#general</TAGMENTION></p></r>", "<r><p>Line one<br/>\n{m}#general</TAGMENTION></p></r>"],
            'a line break after a line break, without Markdown' => ["<r>a<br/>\n{m}\n#general</TAGMENTION></r>", "<r>a<br/>\n<br/>\n{m}#general</TAGMENTION></r>"],
            'a line break opening a paragraph' => ["<r><p>About</p>\n<p>{m}\n#general</TAGMENTION></p></r>", "<r><p>About</p>\n<p>\n{m}#general</TAGMENTION></p></r>"],
            'a line break after a quote, without Markdown' => ["<r><QUOTE><s>[quote]</s>hi<e>[/quote]</e></QUOTE>{m}\n#general</TAGMENTION></r>", "<r><QUOTE><s>[quote]</s>hi<e>[/quote]</e></QUOTE>\n{m}#general</TAGMENTION></r>"],
            'a second line break after a quote, without Markdown' => ["<r><QUOTE><s>[quote]</s>hi<e>[/quote]</e></QUOTE>\n{m}\n#general</TAGMENTION></r>", "<r><QUOTE><s>[quote]</s>hi<e>[/quote]</e></QUOTE>\n\n{m}#general</TAGMENTION></r>"],
            'a line break opening a block, without Markdown' => ["<r><CENTER><s>[center]</s>{m}\n#general</TAGMENTION><e>[/center]</e></CENTER></r>", "<r><CENTER><s>[center]</s>\n{m}#general</TAGMENTION><e>[/center]</e></CENTER></r>"],
            'nothing, at the start' => ['<r><p>{m}#general</TAGMENTION> rocks</p></r>', '<r><p>{m}#general</TAGMENTION> rocks</p></r>'],
            'nothing, as parsed now' => ['<r><p>About {m}#general</TAGMENTION></p></r>', '<r><p>About {m}#general</TAGMENTION></p></r>'],
        ];
    }
}
