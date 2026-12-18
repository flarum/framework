<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Api\Schema;

use Flarum\Api\Schema\Str;
use Flarum\Testing\unit\TestCase;
use PHPUnit\Framework\Attributes\Test;

class HasValidationRulesTest extends TestCase
{
    #[Test]
    public function remove_rule_by_name_drops_it_with_any_parameters()
    {
        $field = Str::make('a')
            ->requiredOnCreateWithout(['token'])
            ->requiredOnUpdateWithout(['nickname'])
            ->rule('required_with_all:b')
            ->minLength(3)
            ->removeRule('required_without');

        $this->assertSame(['string', 'required_with_all:b', 'min:3'], array_column($field->getRules(), 'rule'));
    }

    #[Test]
    public function remove_rule_with_parameters_drops_only_that_rule()
    {
        $field = Str::make('a')
            ->requiredOnCreateWithout(['token'])
            ->requiredOnCreateWithout(['token', 'nickname'])
            ->removeRule('required_without:token');

        $this->assertSame(['string', 'required_without:token,nickname'], array_column($field->getRules(), 'rule'));
    }

    #[Test]
    public function remove_rule_keeps_rule_objects_and_closures()
    {
        $field = Str::make('a')
            ->rule(fn () => 'required')
            ->unique('users', 'username')
            ->required()
            ->removeRule('required');

        $rules = array_column($field->getRules(), 'rule');

        $this->assertSame(['string'], array_values(array_filter($rules, 'is_string')));
        $this->assertCount(3, $rules);
    }
}
