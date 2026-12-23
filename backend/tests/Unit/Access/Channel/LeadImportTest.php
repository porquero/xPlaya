<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Channel;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Channel\ChannelActor;
use Xplaya\Core\Access\Channel\ChannelEventFailedException;
use Xplaya\Core\Access\Channel\GraphClient;
use Xplaya\Core\Access\Channel\LeadConfig;
use Xplaya\Core\Access\Channel\LeadImporter;
use Xplaya\Core\Access\Channel\LeadMapper;
use Xplaya\Core\Access\Channel\LeadStore;
use Xplaya\Core\Access\Channel\PhoneNumber;
use Xplaya\Core\Access\Connector\OutboundRequest;
use Xplaya\Core\Access\Connector\OutboundResponse;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\HttpCallerInterface;
use Xplaya\Core\Access\Contract\ScopeResolverInterface;
use Xplaya\Core\Access\Contract\ServiceCredentialGatewayInterface;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldEnumOption;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Query\ResultCollection;
use Xplaya\Core\Access\Query\ScopePredicate;
use Xplaya\Core\Admin\LeadConfigAdministrator;
use Xplaya\Core\Infrastructure\Crypto\OpenSslSecretCipher;

final class LeadImportTest extends TestCase
{
    private static function meta(): EntityMeta
    {
        $text = static fn (string $name, ?FieldFormat $format = null, bool $required = false): FieldDefinition
            => new FieldDefinition($name, $name, FieldType::String, FieldVisibility::Standard, format: $format, required: $required);
        $list = static fn (string $name, string ...$values): FieldDefinition => new FieldDefinition(
            $name,
            $name,
            FieldType::Enum,
            FieldVisibility::Standard,
            enumOptions: array_map(static fn (string $v): FieldEnumOption => new FieldEnumOption($v, ucfirst($v)), $values),
        );

        return new EntityMeta('Prospect', 'xplaya_prospect', true, true, [
            $text('externalId'),
            $text('name'),
            $text('phone', FieldFormat::Phone),
            $text('email', FieldFormat::Email),
            $text('owner', required: true),
            $text('district'),
            new FieldDefinition('detail', 'detail', FieldType::Text, FieldVisibility::Standard),
            $list('origin', 'form', 'facebook'),
            $list('status', 'new', 'derived'),
        ], [], new Layout([], []));
    }

    /** @param array<string, string> $values */
    private static function config(array $values = ['originForm' => 'form', 'statusNew' => 'new']): LeadConfig
    {
        return new LeadConfig('svc', 'Prospect', 'externalId', [
            'name' => 'name', 'phone' => 'phone', 'email' => 'email', 'detail' => 'detail', 'origin' => 'origin', 'status' => 'status',
        ], ['¿Tu nombre?' => 'name', '¿En qué comuna vives?' => 'district'], $values);
    }

    public function testPhoneGetsTheCountryCode(): void
    {
        self::assertSame('+56912345678', PhoneNumber::normalize('9 1234 5678', '56'));
        self::assertSame('+56912345678', PhoneNumber::normalize('56912345678', '56'));
        self::assertSame('+56912345678', PhoneNumber::normalize('+56 9 1234-5678', '56'));
        self::assertSame('+5491112345678', PhoneNumber::normalize('+54 9 11 1234 5678', '56'));
        self::assertSame('123', PhoneNumber::normalize('123', '56'));
    }

    public function testAnswersGoToTheirFieldsAndWhatDoesNotFitStaysInTheDetail(): void
    {
        $values = (new LeadMapper())->map(self::config(), self::meta(), [
            '¿Tu nombre?' => 'Camila Soto',
            'phone_number' => '912345678',
            'email' => 'no-es-un-correo',
            'en_qué_comuna_vives' => 'Providencia',
            'otra pregunta' => 'otra respuesta',
        ], ['campaign' => 'Invierno']);

        self::assertSame('Camila Soto', $values['name']);
        self::assertSame('+56912345678', $values['phone']);
        self::assertSame('Providencia', $values['district']);
        self::assertSame('form', $values['origin']);
        self::assertSame('new', $values['status']);
        self::assertArrayNotHasKey('email', $values);
        self::assertStringContainsString('email: no-es-un-correo', $values['detail']);
        self::assertStringContainsString('otra pregunta: otra respuesta', $values['detail']);
        self::assertStringContainsString('Campaña: Invierno', $values['detail']);
    }

    public function testAnUpdateWritesNoEmptyValuesAndKeepsTheStatus(): void
    {
        $data = $this->createMock(DataAccessInterface::class);
        $data->method('list')->willReturn(new ResultCollection([['id' => 'r1']], 1));
        $data->expects(self::never())->method('create');
        $data->expects(self::once())->method('update')->with('Prospect', 'r1', ['name' => 'Camila', 'origin' => 'form']);

        $result = (new LeadStore($data))->upsert(
            self::config(),
            new \Xplaya\Core\Access\UserContext('svc', [], [], \Xplaya\Core\Access\Permission\UserType::Service),
            'lead_1',
            ['name' => 'Camila', 'phone' => '', 'origin' => 'form', 'status' => 'new'],
        );

        self::assertFalse($result->created);
    }

    public function testALeadFromMetaCreatesTheRecordEvenWithoutTheAdData(): void
    {
        $gateway = new InMemoryChannelGateway();
        $cipher = new OpenSslSecretCipher('x');
        $gateway->pageToken = $cipher->encrypt('token-pagina');
        $gateway->leadConfig = self::config()->toArray();

        $http = $this->createMock(HttpCallerInterface::class);
        $http->method('send')->willReturnCallback(static function (OutboundRequest $request): OutboundResponse {
            self::assertStringNotContainsString('token-pagina', $request->url);
            if (str_contains($request->url, 'campaign_name')) {
                return new OutboundResponse(400, '', 1, body: '{"error":{"code":200}}');
            }

            return new OutboundResponse(200, '', 1, body: '{"field_data":[{"name":"full_name","values":["Camila Soto"]}]}');
        });
        $data = $this->createMock(DataAccessInterface::class);
        $data->method('list')->willReturn(new ResultCollection([], 0));
        $data->expects(self::once())->method('create')
            ->with('Prospect', self::callback(static fn (array $v): bool => $v['externalId'] === 'lead_42' && $v['name'] === 'Camila Soto'))
            ->willReturn('r9');

        $result = $this->importer($gateway, $cipher, $http, $data)->fromMeta('42');

        self::assertTrue($result->created);
        self::assertSame('r9', $result->recordId);
    }

    public function testADryRunWritesNothingAndAnIdThatIsNotANumberIsRefused(): void
    {
        $gateway = new InMemoryChannelGateway();
        $gateway->leadConfig = self::config()->toArray();
        $data = $this->createMock(DataAccessInterface::class);
        $data->method('list')->willReturn(new ResultCollection([], 0));
        $data->expects(self::never())->method('create');
        $importer = $this->importer($gateway, new OpenSslSecretCipher('x'), $this->createMock(HttpCallerInterface::class), $data);

        self::assertFalse($importer->sample(['full_name' => 'Camila'])->written);

        $this->expectException(ChannelEventFailedException::class);
        $importer->fromMeta('42/../me');
    }

    public function testSavingValidatesFieldsValuesAndPermissions(): void
    {
        $gateway = new InMemoryChannelGateway();
        $data = $this->createMock(DataAccessInterface::class);
        $data->method('canEditAny')->willReturn(true);
        $data->method('creatableFieldNames')->willReturn(['externalId', 'name', 'phone', 'email', 'detail', 'origin', 'status', 'district']);
        $scopes = $this->createMock(ScopeResolverInterface::class);
        $scopes->method('resolve')->willReturn(ScopePredicate::full(['r']));
        $admin = new LeadConfigAdministrator(
            $gateway,
            $this->entities(),
            $this->actors($gateway),
            $scopes,
            $data,
            $this->importer($gateway, new OpenSslSecretCipher('x'), $this->createMock(HttpCallerInterface::class), $data),
        );

        $bad = $admin->save(self::config(['originForm' => 'radio', 'statusNew' => 'new']));
        self::assertStringContainsString('radio', implode(' ', $bad['problems']));
        self::assertSame([], $gateway->leadConfig);

        $reserved = $admin->save(new LeadConfig('svc', 'Prospect', 'externalId', ['status' => 'status'], ['¿Algo?' => 'status'], ['statusNew' => 'new']));
        self::assertStringContainsString('llena solo', implode(' ', $reserved['problems']));

        $good = $admin->save(self::config());
        self::assertSame([], $good['problems']);
        self::assertStringContainsString('owner', implode(' ', $good['warnings']));
        self::assertSame('Prospect', $gateway->leadConfig['entityType']);
    }

    private function entities(): EntityMetaProviderInterface
    {
        $entities = $this->createMock(EntityMetaProviderInterface::class);
        $entities->method('has')->willReturn(true);
        $entities->method('get')->willReturn(self::meta());

        return $entities;
    }

    private function actors(InMemoryChannelGateway $gateway): ChannelActor
    {
        $credentials = $this->createMock(ServiceCredentialGatewayInterface::class);
        $credentials->method('findRoleIds')->willReturn(['r']);

        return new ChannelActor($gateway, $credentials);
    }

    private function importer(InMemoryChannelGateway $gateway, OpenSslSecretCipher $cipher, HttpCallerInterface $http, DataAccessInterface $data): LeadImporter
    {
        return new LeadImporter($gateway, $cipher, new GraphClient($http), $this->entities(), $this->actors($gateway), new LeadStore($data));
    }
}
