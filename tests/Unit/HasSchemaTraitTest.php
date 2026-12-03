<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Model;
use Jengo\Schema\Attributes\Field;
use Jengo\Schema\Attributes\Model as SchemaModel;
use Jengo\Schema\Attributes\PrimaryKey;
use Jengo\Schema\Attributes\UseSchema;
use Jengo\Schema\Query\FluentQueryAPI;
use Jengo\Schema\Traits\HasSchema;
use RuntimeException;
use Tests\Support\Entity\User;
use Tests\Support\Schemas\UserSchema;
use Tests\TestCase;

#[UseSchema(UserSchema::class)]
class SchemaLinkedUserModel extends Model
{
    use HasSchema;

    protected $table = 'users';
}

class PropertyLinkedUserModel extends Model
{
    use HasSchema;

    protected $table = 'users';
    protected string $schema = UserSchema::class;
}

class UnlinkedModel extends Model
{
    use HasSchema;

    protected $table = 'users';
}

class BaseModelWithInit extends Model
{
    public bool $baseInitializeRan = false;

    protected function initialize(): void
    {
        $this->baseInitializeRan = true;
    }
}

#[UseSchema(UserSchema::class)]
class ModelWithParentInit extends BaseModelWithInit
{
    use HasSchema;

    protected $table = 'users';
}

#[SchemaModel(CustomPkModel::class)]
class CustomPkSchema
{
    #[PrimaryKey()]
    public string $uuid;

    #[Field()]
    public string $title;
}

#[UseSchema(CustomPkSchema::class)]
class CustomPkModel extends Model
{
    use HasSchema;

    protected $table = 'custom_pk';
    protected $useAutoIncrement = false;
}

/**
 * @internal
 */
final class HasSchemaTraitTest extends TestCase
{
    public function testSchemaResolutionViaAttribute(): void
    {
        $this->assertSame(UserSchema::class, SchemaLinkedUserModel::schemaClass());

        $metadata = SchemaLinkedUserModel::schemaMetadata();
        $this->assertSame(UserSchema::class, $metadata->schemaClass);
        $this->assertSame('id', $metadata->primaryKey->name);
    }

    public function testSchemaResolutionViaProperty(): void
    {
        $this->assertSame(UserSchema::class, PropertyLinkedUserModel::schemaClass());
    }

    public function testUnlinkedModelThrowsException(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('uses HasSchema trait but has no #[UseSchema] attribute or $schema property defined');

        UnlinkedModel::schemaClass();
    }

    public function testGatewaysReturnFluentQueryAPI(): void
    {
        $staticBuilder = SchemaLinkedUserModel::schema();
        $this->assertInstanceOf(FluentQueryAPI::class, $staticBuilder);

        $model = new SchemaLinkedUserModel();
        $instanceBuilder = $model->querySchema();
        $this->assertInstanceOf(FluentQueryAPI::class, $instanceBuilder);
    }

    public function testMetadataSynchronizationOnInstantiation(): void
    {
        $model = new SchemaLinkedUserModel();

        // 1. ReturnType synced from schema's entity (User::class)
        $this->assertSame(User::class, $model->returnType);

        // 2. AllowedFields populated from non-derived schema fields
        $this->assertContains('first_name', $model->allowedFields);
        $this->assertContains('last_name', $model->allowedFields);
        $this->assertContains('email', $model->allowedFields);

        // Derived relations like 'files' should not be in allowedFields
        $this->assertNotContains('files', $model->allowedFields);

        // 3. Primary key synced
        $this->assertSame('id', $model->primaryKey);
    }

    public function testCustomPrimaryKeyAndNonAutoIncrementSync(): void
    {
        $model = new CustomPkModel();

        $this->assertSame('uuid', $model->primaryKey);
        $this->assertContains('title', $model->allowedFields);
        // Because useAutoIncrement = false, primaryKey is included in allowedFields
        $this->assertContains('uuid', $model->allowedFields);
    }

    public function testQueryExecutionViaModelGateway(): void
    {
        $results = SchemaLinkedUserModel::schema()
            ->limit(5)
            ->get();

        $this->assertSame(5, $results->count);
        $this->assertCount(5, $results->data);
        $this->assertInstanceOf(User::class, $results->data[0]);
    }

    public function testParentInitializeIsInvokedForModelsUsingHasSchemaTrait(): void
    {
        $model = new ModelWithParentInit();

        $this->assertTrue($model->baseInitializeRan);
    }
}
