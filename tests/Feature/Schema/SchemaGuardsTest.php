<?php

namespace Tests\Feature\Schema;

use App\Hooks\HookRegistry;
use App\Hooks\Owner;
use App\Models\SchemaModel;
use App\Schema\ModelSchema;
use App\Schema\ModelToCheck;
use App\Schema\SchemaGuard;
use App\Schema\SchemaGuards;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Tests\TestCase;

class SchemaGuardsTest extends TestCase
{
    private SchemaGuards $guards;

    protected function setUp(): void
    {
        parent::setUp();

        // An empty registry, without the guards the app adds while it boots.
        $this->app->instance(HookRegistry::class, new HookRegistry($this->app));
        $this->guards = $this->app->make(SchemaGuards::class);
    }

    public function test_the_errors_of_every_guard_come_back_in_order()
    {
        $this->assertSame([], $this->guards->errors(null, new ModelSchema('posts', 'Posts')));

        $this->guards->add('second', $this->guard(['Two.']), 20);
        $this->guards->add('first', $this->guard(['One.', 'And a half.']));

        $this->assertSame(['One.', 'And a half.', 'Two.'], array_column($this->guards->errors(null, new ModelSchema('posts', 'Posts')), 'message'));
    }

    public function test_the_first_guard_with_a_reason_answers_why_a_model_cannot_be_deleted()
    {
        $this->guards->add('quiet', $this->guard([]));
        $this->assertNull($this->guards->deleteProblem(new SchemaModel));

        $this->guards->add('later', $this->guard([], 'The later reason.'), 20);
        $this->guards->add('sooner', $this->guard([], 'The first reason.'));

        $this->assertSame('The first reason.', $this->guards->deleteProblem(new SchemaModel));
    }

    public function test_a_module_guard_that_throws_refuses_the_save_and_the_delete()
    {
        app(HookRegistry::class)->asOwner(new Owner('shop', 'Shop', ['model_guard']), fn () => $this->guards->add('shop.orders', $this->broken()));

        $this->assertSame(
            [['field_uuid' => null, 'message' => 'The module Shop could not check this, so nothing was saved.']],
            $this->guards->errors(null, new ModelSchema('posts', 'Posts')),
        );
        $this->assertSame('The module Shop could not check this, so nothing was deleted.', $this->guards->deleteProblem(new SchemaModel));
    }

    public function test_something_that_is_not_a_guard_is_refused()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[shop.stock]');

        $this->guards->add('shop.stock', stdClass::class);
    }

    private function broken(): SchemaGuard
    {
        return new class implements SchemaGuard
        {
            public function errors(ModelToCheck $change): array
            {
                return ['Not a pair.'];
            }

            public function deleteProblem(SchemaModel $model): ?string
            {
                throw new RuntimeException('The guard broke.');
            }
        };
    }

    /**
     * @param  list<string>  $errors
     */
    private function guard(array $errors, ?string $deleteProblem = null): SchemaGuard
    {
        return new class($errors, $deleteProblem) implements SchemaGuard
        {
            /**
             * @param  list<string>  $errors
             */
            public function __construct(private readonly array $errors, private readonly ?string $deleteProblem) {}

            public function errors(ModelToCheck $change): array
            {
                return array_map(fn (string $message) => ['field_uuid' => null, 'message' => $message], $this->errors);
            }

            public function deleteProblem(SchemaModel $model): ?string
            {
                return $this->deleteProblem;
            }
        };
    }
}
