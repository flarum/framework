<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Database;

use Carbon\CarbonInterface;
use Flarum\Database\AbstractModel;
use Flarum\Testing\unit\TestCase;

class AbstractModelCastsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        AbstractModel::$customCasts = [];
        AbstractModel::flushCastsCache();
    }

    protected function tearDown(): void
    {
        AbstractModel::$customCasts = [];
        AbstractModel::flushCastsCache();

        parent::tearDown();
    }

    public function test_it_includes_casts_declared_on_the_model(): void
    {
        $model = new AbstractModelCastsTestModel;

        $this->assertSame('bool', $model->getCasts()['is_native'] ?? null);
    }

    public function test_it_includes_custom_casts_registered_for_the_model(): void
    {
        AbstractModel::$customCasts[AbstractModelCastsTestModel::class] = ['extended' => 'datetime'];

        $model = new AbstractModelCastsTestModel;

        $this->assertSame('datetime', $model->getCasts()['extended'] ?? null);
    }

    public function test_custom_casts_override_casts_declared_on_the_model(): void
    {
        AbstractModel::$customCasts[AbstractModelCastsTestModel::class] = ['is_native' => 'int'];

        $model = new AbstractModelCastsTestModel;

        $this->assertSame('int', $model->getCasts()['is_native'] ?? null);
    }

    public function test_it_inherits_custom_casts_registered_against_a_parent_class(): void
    {
        AbstractModel::$customCasts[AbstractModelCastsTestModel::class] = ['from_parent' => 'int'];

        $model = new AbstractModelCastsTestChildModel;

        $this->assertSame('int', $model->getCasts()['from_parent'] ?? null);
    }

    public function test_casts_registered_on_a_child_override_the_parent(): void
    {
        AbstractModel::$customCasts[AbstractModelCastsTestModel::class] = ['overridden' => 'int'];
        AbstractModel::$customCasts[AbstractModelCastsTestChildModel::class] = ['overridden' => 'bool'];

        $model = new AbstractModelCastsTestChildModel;

        $this->assertSame('bool', $model->getCasts()['overridden'] ?? null);
    }

    public function test_two_instances_of_the_same_model_resolve_the_same_casts(): void
    {
        AbstractModel::$customCasts[AbstractModelCastsTestModel::class] = ['shared' => 'bool'];

        $this->assertEquals(
            (new AbstractModelCastsTestModel)->getCasts(),
            (new AbstractModelCastsTestModel)->getCasts()
        );
    }

    public function test_sibling_models_do_not_share_each_others_casts(): void
    {
        // A per-class cache keyed carelessly (or not keyed at all) would leak
        // the first model's casts onto the second.
        AbstractModel::$customCasts[AbstractModelCastsTestModel::class] = ['only_on_parent' => 'bool'];
        AbstractModel::$customCasts[AbstractModelCastsTestSiblingModel::class] = ['only_on_sibling' => 'int'];

        (new AbstractModelCastsTestModel)->getCasts();

        $sibling = (new AbstractModelCastsTestSiblingModel)->getCasts();

        $this->assertArrayNotHasKey('only_on_parent', $sibling);
        $this->assertSame('int', $sibling['only_on_sibling'] ?? null);
    }

    public function test_casts_registered_after_a_first_resolution_are_picked_up(): void
    {
        // Extenders mutate $customCasts during boot, which can happen after a
        // model has already resolved its casts once. A cache that never
        // invalidates would silently ignore the newly registered cast.
        $this->assertArrayNotHasKey('late', (new AbstractModelCastsTestModel)->getCasts());

        AbstractModel::$customCasts[AbstractModelCastsTestModel::class] = ['late' => 'bool'];
        AbstractModel::flushCastsCache();

        $this->assertSame('bool', (new AbstractModelCastsTestModel)->getCasts()['late'] ?? null);
    }

    public function test_instance_casts_added_via_merge_casts_are_honored_after_caching(): void
    {
        AbstractModel::$customCasts[AbstractModelCastsTestModel::class] = ['extended' => 'int'];

        (new AbstractModelCastsTestModel)->getCasts();

        $model = (new AbstractModelCastsTestModel)
            ->mergeCasts(['query_time' => 'datetime'])
            ->setRawAttributes(['query_time' => '2026-01-01 00:00:00']);

        $casts = $model->getCasts();

        $this->assertSame('bool', $casts['is_native'] ?? null);
        $this->assertSame('int', $casts['extended'] ?? null);
        $this->assertSame('datetime', $casts['query_time'] ?? null);
        $this->assertInstanceOf(CarbonInterface::class, $model->getAttribute('query_time'));
    }

    public function test_merge_casts_updates_previously_resolved_casts_on_the_same_instance(): void
    {
        $model = new AbstractModelCastsTestModel;
        $this->assertSame('bool', $model->getCasts()['is_native']);

        $model->mergeCasts(['is_native' => 'int']);

        $this->assertSame('int', $model->getCasts()['is_native']);
    }

    public function test_cached_casts_follow_changes_to_the_primary_key(): void
    {
        $model = new AbstractModelCastsTestModel;
        $this->assertSame('int', $model->getCasts()['id']);

        $model->setKeyName('uuid');
        $this->assertArrayNotHasKey('id', $model->getCasts());
        $this->assertSame('int', $model->getCasts()['uuid']);

        $model->setKeyType('string');
        $this->assertSame('string', $model->getCasts()['uuid']);

        $model->setIncrementing(false);
        $this->assertArrayNotHasKey('uuid', $model->getCasts());
    }

    public function test_instance_casts_added_before_caching_do_not_leak_to_other_instances(): void
    {
        AbstractModel::$customCasts[AbstractModelCastsTestModel::class] = ['extended' => 'int'];

        $first = (new AbstractModelCastsTestModel)->mergeCasts(['query_time' => 'datetime']);
        $this->assertSame('datetime', $first->getCasts()['query_time'] ?? null);

        $second = (new AbstractModelCastsTestModel)->setRawAttributes(['query_time' => '2026-01-01 00:00:00']);

        $this->assertArrayNotHasKey('query_time', $second->getCasts());
        $this->assertSame('2026-01-01 00:00:00', $second->getAttribute('query_time'));
    }

    public function test_instance_casts_work_without_custom_casts_registered(): void
    {
        $first = (new AbstractModelCastsTestModel)->mergeCasts(['first_only' => 'int']);
        $this->assertSame('int', $first->getCasts()['first_only'] ?? null);

        $second = new AbstractModelCastsTestModel;
        $this->assertArrayNotHasKey('first_only', $second->getCasts());

        $third = (new AbstractModelCastsTestModel)->mergeCasts(['third_only' => 'datetime']);
        $this->assertSame('datetime', $third->getCasts()['third_only'] ?? null);
        $this->assertArrayNotHasKey('third_only', $second->getCasts());
    }
}

class AbstractModelCastsTestModel extends AbstractModel
{
    protected $dateFormat = 'Y-m-d H:i:s';

    protected $casts = ['is_native' => 'bool'];
}

class AbstractModelCastsTestChildModel extends AbstractModelCastsTestModel
{
}

class AbstractModelCastsTestSiblingModel extends AbstractModel
{
}
