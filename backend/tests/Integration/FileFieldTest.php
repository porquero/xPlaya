<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\FileGatewayInterface;
use Xplaya\Core\Access\Contract\FileStorageInterface;
use Xplaya\Core\Access\Exception\InvalidFileException;
use Xplaya\Core\Access\FileUploads;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FileList;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;

/** The file field: upload, attach on save, replace, and what may be referenced. */
final class FileFieldTest extends KernelTestCase
{
    private DataAccessInterface $dataAccess;
    private FileUploads $uploads;
    private FileGatewayInterface $files;
    private FileStorageInterface $storage;
    private UserContext $camila;
    private UserContext $other;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        /** @var Connection $connection */
        $connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->uploads = $container->get('test.xplaya.file_uploads');
        $this->files = $container->get(FileGatewayInterface::class);
        $this->storage = $container->get(FileStorageInterface::class);

        $database = dirname(__DIR__, 3) . '/database';
        foreach (['schema.sql', 'seed_base.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql);
            if ($file === 'schema.sql') {
                foreach ($connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            foreach ((new \Xplaya\Core\Access\Migration\SqlStatementSplitter())->split($sql) as $statement) {
                $connection->executeStatement($statement);
            }
        }

        $synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $synchronizer->createEntity('Contrato', 'contrato');
        $synchronizer->addField('Contrato', 'documento', 'documento', FieldType::File, nullable: true);

        $synchronizer->addField('Contrato', 'anexos', 'anexos', FieldType::Files, nullable: true);

        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $this->other = new UserContext('user-otra', ['role-admin'], [], UserType::Regular);
    }

    private function tmp(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xpf');
        file_put_contents($path, $content);

        return $path;
    }

    public function test_an_uploaded_file_attaches_when_the_record_is_saved(): void
    {
        $fileId = $this->uploads->upload('Contrato', null, 'documento', 'contrato.pdf', $this->tmp("%PDF-1.4 test"), $this->camila);
        self::assertNull($this->files->find($fileId)['recordId']);

        $id = $this->dataAccess->create('Contrato', ['name' => 'C1', 'documento' => $fileId], $this->camila);

        self::assertSame($id, $this->files->find($fileId)['recordId']);
        self::assertSame($fileId, $this->dataAccess->find('Contrato', $id, $this->camila)['documento']);
        self::assertSame('contrato.pdf', $this->files->find($fileId)['originalName']);
        self::assertSame('%PDF-1.4 test', stream_get_contents($this->storage->read($this->files->find($fileId)['storageKey'])));
    }

    public function test_replacing_the_file_marks_the_old_one_deleted(): void
    {
        $first = $this->uploads->upload('Contrato', null, 'documento', 'a.txt', $this->tmp('uno'), $this->camila);
        $id = $this->dataAccess->create('Contrato', ['name' => 'C1', 'documento' => $first], $this->camila);

        $second = $this->uploads->upload('Contrato', $id, 'documento', 'b.txt', $this->tmp('dos'), $this->camila);
        $this->dataAccess->update('Contrato', $id, ['documento' => $second], $this->camila);

        self::assertNull($this->files->find($first));
        self::assertSame($id, $this->files->find($second)['recordId']);
    }

    public function test_a_file_of_another_person_or_field_cannot_be_referenced(): void
    {
        $fileId = $this->uploads->upload('Contrato', null, 'documento', 'a.txt', $this->tmp('uno'), $this->camila);

        $this->expectException(InvalidFileException::class);
        $this->dataAccess->create('Contrato', ['name' => 'C1', 'documento' => $fileId], $this->other);
    }

    public function test_a_file_already_attached_to_a_record_cannot_be_reused_in_another(): void
    {
        $fileId = $this->uploads->upload('Contrato', null, 'documento', 'a.txt', $this->tmp('uno'), $this->camila);
        $this->dataAccess->create('Contrato', ['name' => 'C1', 'documento' => $fileId], $this->camila);

        $this->expectException(InvalidFileException::class);
        $this->dataAccess->create('Contrato', ['name' => 'C2', 'documento' => $fileId], $this->camila);
    }

    public function test_dangerous_empty_and_oversized_files_are_refused(): void
    {
        foreach ([['x.php', '<?php echo 1;'], ['x.pdf', ''], ['x.exe', 'MZ'], ['sin-extension', 'abc']] as [$name, $content]) {
            try {
                $this->uploads->upload('Contrato', null, 'documento', $name, $this->tmp($content), $this->camila);
                self::fail("{$name} should have been refused");
            } catch (InvalidFileException) {
                self::assertTrue(true);
            }
        }

        $this->expectException(InvalidFileException::class);
        $this->uploads->upload('Contrato', null, 'documento', 'big.txt', $this->tmp(str_repeat('a', 11 * 1024 * 1024)), $this->camila);
    }

    public function test_html_content_is_refused_even_with_a_harmless_extension(): void
    {
        $this->expectException(InvalidFileException::class);
        $this->uploads->upload('Contrato', null, 'documento', 'x.txt', $this->tmp('<!DOCTYPE html><html><body><script>alert(1)</script></body></html>'), $this->camila);
    }

    public function test_several_files_attach_and_the_removed_one_is_marked_deleted(): void
    {
        $first = $this->uploads->upload('Contrato', null, 'anexos', 'a.txt', $this->tmp('uno'), $this->camila);
        $second = $this->uploads->upload('Contrato', null, 'anexos', 'b.txt', $this->tmp('dos'), $this->camila);
        $id = $this->dataAccess->create('Contrato', ['name' => 'C1', 'anexos' => "{$first},{$second}"], $this->camila);

        self::assertSame($id, $this->files->find($first)['recordId']);
        self::assertSame($id, $this->files->find($second)['recordId']);

        $third = $this->uploads->upload('Contrato', $id, 'anexos', 'c.txt', $this->tmp('tres'), $this->camila);
        $this->dataAccess->update('Contrato', $id, ['anexos' => [$second, $third]], $this->camila);

        self::assertNull($this->files->find($first));
        self::assertSame("{$second},{$third}", $this->dataAccess->find('Contrato', $id, $this->camila)['anexos']);

        $this->dataAccess->update('Contrato', $id, ['anexos' => ''], $this->camila);

        self::assertNull($this->files->find($second));
        self::assertNull($this->dataAccess->find('Contrato', $id, $this->camila)['anexos']);
    }

    public function test_one_foreign_file_in_a_list_rejects_the_whole_save(): void
    {
        $mine = $this->uploads->upload('Contrato', null, 'anexos', 'a.txt', $this->tmp('uno'), $this->camila);
        $foreign = $this->uploads->upload('Contrato', null, 'anexos', 'b.txt', $this->tmp('dos'), $this->other);

        $this->expectException(InvalidFileException::class);
        $this->dataAccess->create('Contrato', ['name' => 'C1', 'anexos' => "{$mine},{$foreign}"], $this->camila);
    }

    public function test_a_files_field_has_a_limit(): void
    {
        $ids = implode(',', array_map(static fn (int $n): string => "file-{$n}", range(1, FileList::MAX_FILES + 1)));

        $this->expectException(InvalidFileException::class);
        $this->dataAccess->create('Contrato', ['name' => 'C1', 'anexos' => $ids], $this->camila);
    }
}
