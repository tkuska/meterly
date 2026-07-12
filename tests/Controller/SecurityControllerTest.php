<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SecurityControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $client = self::createClient();

        $client->request('GET', '/meters');

        self::assertResponseRedirects('/login');
    }

    public function testAnonymousUserIsRedirectedToLoginFromReadings(): void
    {
        $client = self::createClient();

        $client->request('GET', '/readings');

        self::assertResponseRedirects('/login');
    }

    public function testLoginPageRenders(): void
    {
        $client = self::createClient();

        $crawler = $client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Logowanie');
        self::assertCount(1, $crawler->filter('input[name="_username"]'));
        self::assertCount(1, $crawler->filter('input[name="_password"]'));
        self::assertCount(1, $crawler->filter('input[name="_remember_me"]'));
        self::assertSelectorTextContains('label[for="remember-me"]', 'Nie wylogowuj mnie');
    }

    public function testLoginWithRememberMeSetsPersistentCookie(): void
    {
        $client = self::createClient();

        $client->request('GET', '/login');
        $client->submitForm('Zaloguj', [
            '_username' => 'tomek',
            '_password' => 'k88050115213',
            '_remember_me' => '1',
        ]);

        self::assertResponseRedirects('/meters');
        $rememberMeCookie = $client->getCookieJar()->get('METERLY_REMEMBER_ME');
        self::assertNotNull($rememberMeCookie);
        self::assertGreaterThan(time(), $rememberMeCookie->getExpiresTime());
    }
}
