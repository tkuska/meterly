<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ProgressiveWebAppTest extends WebTestCase
{
    public function testInstallControlsAreAvailableBeforeAndAfterLogin(): void
    {
        $client = self::createClient();
        $client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[lang="pl"]');
        self::assertSelectorExists('link[rel="manifest"][href="/manifest.webmanifest"]');
        self::assertSelectorExists('link[rel="apple-touch-icon"][href="/icons/apple-touch-icon.png"]');
        self::assertSelectorCount(1, '[data-controller="install"][hidden]');

        $provider = self::getContainer()->get('security.user.provider.concrete.users_in_memory');
        $client->loginUser($provider->loadUserByIdentifier('tomek'));
        $client->request('GET', '/meters');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '#mainNavigation [data-controller="install"]');
        self::assertSelectorExists('link[rel="manifest"][href="/manifest.webmanifest"]');
    }

    public function testManifestLaunchAndShortcutStillRequireAuthentication(): void
    {
        $client = self::createClient();
        $public = self::getContainer()->getParameter('kernel.project_dir').'/public';
        $manifest = json_decode(file_get_contents($public.'/manifest.webmanifest'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('standalone', $manifest['display']);
        self::assertSame('/', $manifest['id']);
        self::assertSame('/', $manifest['scope']);
        self::assertSame('/', $manifest['start_url']);
        self::assertSame('/readings', $manifest['shortcuts'][0]['url']);

        foreach ([$manifest['start_url'], $manifest['shortcuts'][0]['url']] as $url) {
            $client->request('GET', $url);
            self::assertResponseRedirects('/login');
        }

        $icons = [];
        foreach ($manifest['icons'] as $icon) {
            $dimensions = getimagesize($public.$icon['src']);
            self::assertIsArray($dimensions);
            self::assertSame($icon['type'], $dimensions['mime']);
            self::assertSame($icon['sizes'], $dimensions[0].'x'.$dimensions[1]);
            $icons[$icon['purpose'] ?? 'any'][] = $icon['sizes'];
        }
        self::assertContains('192x192', $icons['any']);
        self::assertContains('512x512', $icons['any']);
        self::assertContains('512x512', $icons['maskable']);
        self::assertSame([180, 180], array_slice(getimagesize($public.'/icons/apple-touch-icon.png'), 0, 2));
    }
}
