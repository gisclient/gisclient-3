<?php

use GisClient\Author\Security\AuthenticationHandler;
use GisClient\Author\Security\Guard\BasicAuthAuthenticator;
use GisClient\Author\Security\OwsBasicAuthentication;
use GisClient\Author\Security\Token\PostAuthenticationToken;
use GisClient\Author\Security\Token\SessionTokenStorage;
use GisClient\Author\Security\User\User;
use GisClient\Author\Security\User\UserProviderInterface;
use GisClient\Author\Utils\OwsHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class OwsBasicAuthenticationTest extends TestCase
{
    private $originalHandler;
    private $property;

    protected function setUp(): void
    {
        $this->property = new ReflectionProperty(GCApp::class, 'authenticationHandler');
        $this->property->setAccessible(true);
        $this->originalHandler = $this->property->getValue();
    }

    protected function tearDown(): void
    {
        $this->property->setValue(null, $this->originalHandler);
    }

    public function testExplicitBasicOverridesAStaleSessionWithoutChangingIt(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $storage = new SessionTokenStorage($session);
        $storage->setToken(new PostAuthenticationToken(new User('previous_user')));
        $provider = $this->createMock(UserProviderInterface::class);
        $provider->expects($this->once())->method('loadUserByUsername')->with('romacapitale')
            ->willReturn(new User('romacapitale', md5('test-password'), null, null, [], [], [], [
                'us_db_role_name' => 'roma_userid_20',
            ]));
        $this->property->setValue(null, new AuthenticationHandler($storage, $provider, new BasicAuthAuthenticator()));
        $before = $session->all();

        $request = Request::create('/services/ows.php', 'GET', [], [], [], [
            'PHP_AUTH_USER' => 'romacapitale',
            'PHP_AUTH_PW' => 'test-password',
        ]);
        $this->assertTrue(OwsBasicAuthentication::isRequested($request));
        $handler = OwsBasicAuthentication::authenticate($request, $provider);
        $this->assertSame('romacapitale', $handler->getToken()->getUsername());
        $this->assertSame('roma_userid_20', $handler->getToken()->getUser()->getExtras()['us_db_role_name']);
        $this->assertSame($handler, GCApp::getAuthenticationHandler());
        $this->assertSame($before, $session->all());
    }

    public function testWrongBasicCredentialsAreRejectedEvenWithAnAuthenticatedSession(): void
    {
        $provider = $this->createMock(UserProviderInterface::class);
        $provider->method('loadUserByUsername')->willReturn(new User('romacapitale', md5('correct')));
        $storage = new SessionTokenStorage(new Session(new MockArraySessionStorage()));
        $storage->setToken(new PostAuthenticationToken(new User('previous_user')));
        $this->property->setValue(null, new AuthenticationHandler($storage, $provider, new BasicAuthAuthenticator()));
        $request = Request::create('/', 'GET', [], [], [], [
            'PHP_AUTH_USER' => 'romacapitale',
            'PHP_AUTH_PW' => 'wrong',
        ]);
        $this->expectException(Exception::class);
        OwsBasicAuthentication::authenticate($request, $provider);
    }

    public function testEveryBasicRequestReloadsTheUserAndRole(): void
    {
        $provider = $this->createMock(UserProviderInterface::class);
        $provider->expects($this->exactly(2))->method('loadUserByUsername')->willReturnOnConsecutiveCalls(
            new User('client', md5('test'), null, null, [], [], [], [
                'us_db_role_name' => 'first_role',
            ]),
            new User('client', md5('test'), null, null, [], [], [], [
                'us_db_role_name' => 'updated_role',
            ])
        );
        $request = Request::create('/', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('client:test'),
        ]);
        $first = OwsBasicAuthentication::authenticate($request, $provider);
        $second = OwsBasicAuthentication::authenticate($request, $provider);
        $this->assertSame('first_role', $first->getToken()->getUser()->getExtras()['us_db_role_name']);
        $this->assertSame('updated_role', $second->getToken()->getUser()->getExtras()['us_db_role_name']);
    }

    public function testExplicitLayerPermissionsAreUsedWithoutConsultingTheSession(): void
    {
        $permissions = [
            'roma' => [
                's3' => [
                    'WMS' => 1,
                    'WFS' => 0,
                ],
            ],
        ];
        $this->assertTrue(OwsHandler::checkLayer('roma', 'WMS', 's3', $permissions));
        $this->assertFalse(OwsHandler::checkLayer('roma', 'WFS', 's3', $permissions));
        $this->assertFalse(OwsHandler::checkLayer('roma', 'WMS', 's3', []));
    }

    public function testMissingOrOtherAuthorizationDoesNotSelectBasic(): void
    {
        $this->assertFalse(OwsBasicAuthentication::isRequested(Request::create('/')));
        $this->assertFalse(OwsBasicAuthentication::isRequested(Request::create('/', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer example',
        ])));
        $this->assertTrue(OwsBasicAuthentication::isRequested(Request::create('/', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Basic invalid',
        ])));
    }

    public function testMalformedBasicCredentialsDoNotFallBackToTheSession(): void
    {
        $provider = $this->createMock(UserProviderInterface::class);
        $provider->expects($this->never())->method('loadUserByUsername');
        $this->expectException(RuntimeException::class);
        OwsBasicAuthentication::authenticate(Request::create('/', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Basic invalid',
        ]), $provider);
    }
}
