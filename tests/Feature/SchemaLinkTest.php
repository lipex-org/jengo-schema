<?php

declare(strict_types=1);

namespace Tests\Feature;

use Config\Database;
use Tests\TestCase;

/**
 * @internal
 */
final class SchemaLinkTest extends TestCase
{
    private string $tempModelDir;
    private string $tempSchemaDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempModelDir = APPPATH . 'Models';
        $this->tempSchemaDir = APPPATH . 'Schemas';

        if (! is_dir($this->tempModelDir)) {
            mkdir($this->tempModelDir, 0755, true);
        }
        if (! is_dir($this->tempSchemaDir)) {
            mkdir($this->tempSchemaDir, 0755, true);
        }

        $this->cleanTempFiles();
    }

    protected function tearDown(): void
    {
        $this->cleanTempFiles();
        parent::tearDown();
    }

    public function testSchemaLinkSpecificModelAndSchema(): void
    {
        $modelPath = $this->tempModelDir . '/TempBookModel.php';
        $schemaPath = $this->tempSchemaDir . '/TempBookSchema.php';

        $modelCode = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class TempBookModel extends Model
{
    protected $table = 'temp_books';
}
PHP;

        $schemaCode = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Schemas;

use Jengo\Schema\Attributes\Model;
use Jengo\Schema\Attributes\PrimaryKey;
use App\Models\TempBookModel;

#[Model(TempBookModel::class)]
class TempBookSchema
{
    #[PrimaryKey()]
    public int $id;
}
PHP;

        file_put_contents($modelPath, $modelCode);
        file_put_contents($schemaPath, $schemaCode);

        require_once $schemaPath;
        require_once $modelPath;

        command('jengo:schema link --model TempBookModel --schema TempBookSchema');

        $updatedContent = file_get_contents($modelPath);

        $this->assertStringContainsString('use Jengo\Schema\Attributes\UseSchema;', $updatedContent);
        $this->assertStringContainsString('use Jengo\Schema\Traits\HasSchema;', $updatedContent);
        $this->assertStringContainsString('use App\Schemas\TempBookSchema;', $updatedContent);
        $this->assertStringContainsString('#[UseSchema(TempBookSchema::class)]', $updatedContent);
        $this->assertStringContainsString('use HasSchema;', $updatedContent);

        // Re-running without --force does not duplicate
        command('jengo:schema link --model TempBookModel --schema TempBookSchema');
        $updatedAgain = file_get_contents($modelPath);
        $this->assertSame(1, substr_count($updatedAgain, '#[UseSchema(TempBookSchema::class)]'));
        $this->assertSame(1, substr_count($updatedAgain, 'use HasSchema;'));
    }

    public function testSchemaLinkDryRunDoesNotModifyFile(): void
    {
        $modelPath = $this->tempModelDir . '/TempArticleModel.php';
        $schemaPath = $this->tempSchemaDir . '/TempArticleSchema.php';

        $modelCode = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class TempArticleModel extends Model
{
    protected $table = 'temp_articles';
}
PHP;

        $schemaCode = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Schemas;

use Jengo\Schema\Attributes\Model;
use Jengo\Schema\Attributes\PrimaryKey;
use App\Models\TempArticleModel;

#[Model(TempArticleModel::class)]
class TempArticleSchema
{
    #[PrimaryKey()]
    public int $id;
}
PHP;

        file_put_contents($modelPath, $modelCode);
        file_put_contents($schemaPath, $schemaCode);

        require_once $schemaPath;
        require_once $modelPath;

        command('jengo:schema link --model TempArticleModel --schema TempArticleSchema --dry-run');

        $content = file_get_contents($modelPath);
        $this->assertStringNotContainsString('UseSchema', $content);
        $this->assertStringNotContainsString('HasSchema', $content);
    }

    public function testGenerateVariantAutoLinksProjectModel(): void
    {
        $forge = Database::forge('tests');
        $forge->addField([
            'id' => ['type' => 'INTEGER', 'auto_increment' => true],
            'title' => ['type' => 'VARCHAR', 'constraint' => 255],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('temp_products', true);

        $modelPath = $this->tempModelDir . '/TempProductModel.php';
        $modelCode = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class TempProductModel extends Model
{
    protected $table = 'temp_products';
}
PHP;
        file_put_contents($modelPath, $modelCode);
        require_once $modelPath;

        command('jengo:schema generate --table temp_products --with-vendor');

        $schemaFile = $this->tempSchemaDir . '/TempProductSchema.php';
        $this->assertFileExists($schemaFile);

        $modelContent = file_get_contents($modelPath);
        $this->assertStringContainsString('use Jengo\Schema\Attributes\UseSchema;', $modelContent);
        $this->assertStringContainsString('use Jengo\Schema\Traits\HasSchema;', $modelContent);
        $this->assertStringContainsString('#[UseSchema(TempProductSchema::class)]', $modelContent);
        $this->assertStringContainsString('use HasSchema;', $modelContent);

        $forge->dropTable('temp_products', true);
    }

    public function testGenerateVariantWithNoLinkFlagDoesNotLinkModel(): void
    {
        $forge = Database::forge('tests');
        $forge->addField([
            'id' => ['type' => 'INTEGER', 'auto_increment' => true],
            'title' => ['type' => 'VARCHAR', 'constraint' => 255],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('temp_items', true);

        $modelPath = $this->tempModelDir . '/TempItemModel.php';
        $modelCode = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class TempItemModel extends Model
{
    protected $table = 'temp_items';
}
PHP;
        file_put_contents($modelPath, $modelCode);
        require_once $modelPath;

        command('jengo:schema generate --table temp_items --with-vendor --no-link');

        $schemaFile = $this->tempSchemaDir . '/TempItemSchema.php';
        $this->assertFileExists($schemaFile);

        $modelContent = file_get_contents($modelPath);
        $this->assertStringNotContainsString('UseSchema', $modelContent);
        $this->assertStringNotContainsString('HasSchema', $modelContent);

        $forge->dropTable('temp_items', true);
    }

    public function testSchemaLinkForceUpdatesExistingLink(): void
    {
        $modelPath = $this->tempModelDir . '/TempPostModel.php';
        $schemaPath1 = $this->tempSchemaDir . '/TempOldSchema.php';
        $schemaPath2 = $this->tempSchemaDir . '/TempNewSchema.php';

        $modelCode = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;
use Jengo\Schema\Attributes\UseSchema;
use Jengo\Schema\Traits\HasSchema;
use App\Schemas\TempOldSchema;

#[UseSchema(TempOldSchema::class)]
class TempPostModel extends Model
{
    use HasSchema;
    protected $table = 'temp_posts';
}
PHP;

        $schemaCode1 = <<<'PHP'
<?php
namespace App\Schemas;
use Jengo\Schema\Attributes\Model;
use Jengo\Schema\Attributes\PrimaryKey;
use App\Models\TempPostModel;
#[Model(TempPostModel::class)]
class TempOldSchema { #[PrimaryKey()] public int $id; }
PHP;

        $schemaCode2 = <<<'PHP'
<?php
namespace App\Schemas;
use Jengo\Schema\Attributes\Model;
use Jengo\Schema\Attributes\PrimaryKey;
use App\Models\TempPostModel;
#[Model(TempPostModel::class)]
class TempNewSchema { #[PrimaryKey()] public int $id; }
PHP;

        file_put_contents($modelPath, $modelCode);
        file_put_contents($schemaPath1, $schemaCode1);
        file_put_contents($schemaPath2, $schemaCode2);

        require_once $schemaPath1;
        require_once $schemaPath2;
        require_once $modelPath;

        command('jengo:schema link --model TempPostModel --schema TempNewSchema --force');

        $updated = file_get_contents($modelPath);
        $this->assertStringContainsString('#[UseSchema(TempNewSchema::class)]', $updated);
        $this->assertStringNotContainsString('TempOldSchema::class', $updated);
    }

    private function cleanTempFiles(): void
    {
        $files = [
            $this->tempModelDir . '/TempBookModel.php',
            $this->tempSchemaDir . '/TempBookSchema.php',
            $this->tempModelDir . '/TempArticleModel.php',
            $this->tempSchemaDir . '/TempArticleSchema.php',
            $this->tempModelDir . '/TempProductModel.php',
            $this->tempSchemaDir . '/TempProductSchema.php',
            $this->tempModelDir . '/TempItemModel.php',
            $this->tempSchemaDir . '/TempItemSchema.php',
            $this->tempModelDir . '/TempPostModel.php',
            $this->tempSchemaDir . '/TempOldSchema.php',
            $this->tempSchemaDir . '/TempNewSchema.php',
        ];

        foreach ($files as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }
}
