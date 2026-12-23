<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Channel;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\DataPrivacyInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\SchemaGatewayInterface;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Admin\ChannelPrivacyAdministrator;
use Xplaya\Core\Admin\SchemaSynchronizer;

final class ChannelPrivacyTest extends TestCase
{
    public function testForgettingAPersonAnonymizesTheRecordAndEmptiesTheHistory(): void
    {
        $gateway = new InMemoryChannelGateway();
        $gateway->leadConfig = [
            'entityType' => 'Lead', 'externalIdField' => 'externalId', 'fields' => ['name' => 'name'],
        ];
        $conversations = new InMemoryConversationGateway();
        $conversations->recordId = 'r1';

        $entities = $this->createMock(EntityMetaProviderInterface::class);
        $entities->method('has')->willReturn(true);
        $data = $this->createMock(DataAccessInterface::class);
        $data->method('find')->willReturn(['id' => 'r1', 'externalId' => 'fb_77']);
        $data->expects(self::once())->method('delete')->with('Lead', 'r1');
        $privacy = $this->createMock(DataPrivacyInterface::class);
        $privacy->expects(self::once())->method('anonymizePersonalData')->with('Lead', 'r1');

        // Only the schema gateway takes part in marking fields as personal.
        $schema = (new \ReflectionClass(SchemaSynchronizer::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(SchemaSynchronizer::class, 'schema'))
            ->setValue($schema, $this->createMock(SchemaGatewayInterface::class));

        $admin = new ChannelPrivacyAdministrator($gateway, $conversations, $entities, $data, $privacy, $schema);

        self::assertNull($admin->erasePerson('r1', true, new UserContext('u1', [], [], UserType::Regular)));
        self::assertSame(['page:77'], $conversations->erased);
        self::assertSame(['fb:77'], $gateway->erasedPeople);
    }
}
