<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Ai\Tests\integration;

use Flarum\Ai\Ai;
use Flarum\Ai\Extend\Ai as AiExtender;
use Flarum\Ai\Testing\InteractsWithAi;
use Flarum\Extend\ErrorHandling;
use Flarum\Foundation\ErrorHandling\Reporter;
use Flarum\Testing\integration\TestCase;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Promptable;
use Laravel\Ai\Tools\Request;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Throwable;

class ToolFailureTest extends TestCase
{
    use InteractsWithAi;

    protected const FEATURE = 'test-ext.writer';

    protected function setUp(): void
    {
        parent::setUp();

        RecordingReporter::$reported = [];

        $this->extension('flarum-ai');
        $this->extend(
            (new AiExtender())->feature(self::FEATURE, 'test-ext.writer_label'),
            (new ErrorHandling())->reporter(RecordingReporter::class)
        );

        $this->aiConnection('claude', ['driver' => 'anthropic', 'url' => 'https://api.anthropic.test/v1']);
        $this->enableAiFeature(self::FEATURE);
    }

    #[Test]
    public function a_tool_that_throws_is_reported_and_the_call_goes_on(): void
    {
        $ai = $this->app()->getContainer()->make(Ai::class);
        $message = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test', 'usage' => ['input_tokens' => 12, 'output_tokens' => 5]];

        Http::fake(['*.test/*' => Http::sequence()
            ->push($message + ['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'FailingTool', 'input' => (object) []]]])
            ->push($message + ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Sorry']]]),
        ]);

        $reply = $ai->feature(self::FEATURE)->asSystem()->prompt(new AgentWithFailingTool(), 'Hello');

        $this->assertSame('Sorry', $reply->text);
        $this->assertSame(['The tool broke'], RecordingReporter::$reported);
    }
}

class RecordingReporter implements Reporter
{
    /**
     * @var string[]
     */
    public static array $reported = [];

    public function report(Throwable $error): void
    {
        self::$reported[] = $error->getMessage();
    }
}

class FailingTool implements Tool
{
    public function description(): string
    {
        return 'Always fails';
    }

    public function handle(Request $request): string
    {
        throw new RuntimeException('The tool broke');
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}

class AgentWithFailingTool implements Agent, HasTools
{
    use Promptable;

    public function instructions(): string
    {
        return 'Be brief';
    }

    public function tools(): iterable
    {
        return [new FailingTool()];
    }
}
