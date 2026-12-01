<?php

declare(strict_types=1);

namespace App\Tests;

use App\Project\Project;
use App\Project\ProjectRepository;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ProjectAccessTest extends WebTestCase
{
    private const string NORTH_SLUG = 'test-demo-sever';
    private const string SOUTH_SLUG = 'test-demo-jih';
    private const string NORTH_ID = '13ed5b3c-aecb-4524-8eea-33f59bc128d5';
    private const string SOUTH_ID = 'c7e713d5-2fc1-4e24-b405-a3db7b34c95d';
    private const string PASSWORD = 'local-test-password';

    public function testAnonymousRequestsRequireLogin(): void
    {
        $client = self::createClient();

        $client->request('GET', '/');
        self::assertResponseRedirects('/login');

        $client->request('GET', '/projects/'.self::NORTH_SLUG);
        self::assertResponseRedirects('/login');

        $client->request('GET', '/projects/unknown');
        self::assertResponseRedirects('/login');

        $client->request('POST', '/new-project', ['name' => 'Nepřihlášený projekt']);
        self::assertResponseRedirects('/login');

        foreach (['investigation', 'history', 'source-status'] as $section) {
            $client->request('GET', '/projects/'.self::NORTH_SLUG.'/'.$section);
            self::assertResponseRedirects('/login');
        }
    }

    public function testHealthReturnsOnlyLiveness(): void
    {
        $client = self::createClient();
        $client->request('GET', '/health');

        self::assertResponseIsSuccessful();
        self::assertSame('application/json', $client->getResponse()->headers->get('Content-Type'));
        self::assertSame('{"status":"ok"}', $client->getResponse()->getContent());
        self::assertNull($client->getResponse()->headers->get('Set-Cookie'));
    }

    public function testLoginRejectsWrongCredentialsAndMissingCsrfToken(): void
    {
        $client = self::createClient();
        $client->request('GET', '/login');
        $client->submitForm('Přihlásit se', [
            '_username' => 'admin',
            '_password' => 'wrong-password',
        ]);
        self::assertResponseRedirects('/login');
        $client->followRedirect();
        self::assertSelectorTextContains('[role=alert]', 'Přihlášení se nepodařilo');

        $client->request('POST', '/login', [
            '_username' => 'admin',
            '_password' => self::PASSWORD,
        ]);
        self::assertResponseRedirects('/login');
        $client->request('GET', '/projects/'.self::NORTH_SLUG);
        self::assertResponseRedirects('/login');
    }

    public function testLoginSwitchesProjectBySlugAndLogoutClearsSession(): void
    {
        $client = self::createClient();
        $this->seedProjects();

        try {
            $client->request('GET', '/projects/'.self::NORTH_SLUG);
            $client->followRedirect();
            $client->submitForm('Přihlásit se', [
                '_username' => 'admin',
                '_password' => self::PASSWORD,
            ]);
            self::assertResponseRedirects('/projects/'.self::NORTH_SLUG);

            $client->followRedirect();
            $this->assertProject('Ukázkový Sever', 'Europe/Prague', self::NORTH_ID, self::SOUTH_ID);
            self::assertSelectorExists('nav [aria-current=page][href="/projects/'.self::NORTH_SLUG.'"]');

            $client->clickLink('Ukázkový Jih');
            $this->assertProject('Ukázkový Jih', 'Pacific/Auckland', self::SOUTH_ID, self::NORTH_ID);
            self::assertSelectorExists('nav [aria-current=page][href="/projects/'.self::SOUTH_SLUG.'"]');

            $client->request('GET', '/projects/'.self::NORTH_SLUG);
            $this->assertProject('Ukázkový Sever', 'Europe/Prague', self::NORTH_ID, self::SOUTH_ID);


            foreach (['investigation', 'history', 'source-status'] as $section) {
                $client->request('GET', '/projects/'.self::NORTH_SLUG.'/'.$section);
                self::assertResponseIsSuccessful();
                $client->clickLink('Ukázkový Jih');
                self::assertSame('/projects/'.self::SOUTH_SLUG.'/'.$section, $client->getRequest()->getPathInfo());
                self::assertResponseIsSuccessful();
                $client->request('GET', '/projects/unknown/'.$section);
                self::assertResponseStatusCodeSame(404);
            }

            $client->request('GET', '/projects/unknown');
            self::assertResponseStatusCodeSame(404);

            $client->request('GET', '/logout');
            self::assertResponseStatusCodeSame(405);
            $client->request('GET', '/projects/'.self::SOUTH_SLUG);
            self::assertResponseIsSuccessful();

            $client->submitForm('Odhlásit se');
            self::assertResponseRedirects('/login');
            $client->request('GET', '/projects/'.self::SOUTH_SLUG);
            self::assertResponseRedirects('/login');
        } finally {
            $this->removeProjects();
        }
    }

    public function testAdminCreatesProjectInBrowserAndContinuesToSourceSettings(): void
    {
        $client = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $slug = 'pilotni-projekt';
        $connection->delete('project', ['slug' => $slug]);
        $this->seedProjects();

        try {
            $client->request('GET', '/projects/'.self::NORTH_SLUG);
            $client->followRedirect();
            $client->submitForm('Přihlásit se', ['_username' => 'admin', '_password' => self::PASSWORD]);
            $client->followRedirect();
            $client->clickLink('Přidat projekt');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('main h1', 'Přidat projekt');

            $client->request('POST', '/new-project', ['name' => 'Pilotní projekt']);
            self::assertResponseStatusCodeSame(403);
            self::assertFalse($connection->fetchOne('SELECT id FROM project WHERE slug = ?', [$slug]));

            $client->request('GET', '/new-project');
            $client->submitForm('Vytvořit projekt', ['name' => 'Pilotní projekt', 'timezone' => 'Europe/Bratislava']);
            self::assertResponseRedirects('/projects/'.$slug.'/sources', 303);
            $client->followRedirect();
            self::assertSelectorTextContains('[role="status"]', 'Projekt byl vytvořen');
            self::assertSelectorTextContains('main', 'Vyberte první zdroj');
            self::assertSelectorExists('#better-stack details:not([open])');
            self::assertSelectorExists('#ga4 details:not([open])');

            $client->request('GET', '/projects/'.$slug);
            self::assertSelectorTextSame('#project-name', 'Pilotní projekt');
            self::assertSelectorTextSame('#project-timezone', 'Europe/Bratislava');
            self::assertSelectorExists('main a[href="/projects/'.$slug.'/sources"]');
            self::assertSelectorNotExists('.metric-strip');

            $client->request('GET', '/new-project');
            $client->submitForm('Vytvořit projekt', ['name' => 'Pilotní projekt']);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('[role="alert"]', 'Tato adresa už patří jinému projektu');
            self::assertSelectorExists('#project-slug[value="pilotni-projekt"]');
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM project WHERE slug = ?', [$slug]));
            self::assertSame(self::NORTH_ID, $connection->fetchOne('SELECT id FROM project WHERE slug = ?', [self::NORTH_SLUG]));
        } finally {
            $connection->delete('project', ['slug' => $slug]);
            $this->removeProjects();
        }
    }

    private function seedProjects(): void
    {
        $this->removeProjects();
        $projects = self::getContainer()->get(ProjectRepository::class);
        $projects->add(new Project(self::NORTH_ID, self::NORTH_SLUG, 'Ukázkový Sever', 'Europe/Prague', true));
        $projects->add(new Project(self::SOUTH_ID, self::SOUTH_SLUG, 'Ukázkový Jih', 'Pacific/Auckland', true));
    }

    private function removeProjects(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->delete('project', ['slug' => self::NORTH_SLUG]);
        $connection->delete('project', ['slug' => self::SOUTH_SLUG]);
    }

    private function assertProject(string $name, string $timezone, string $id, string $otherId): void
    {
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('main #project-name', $name);
        self::assertSelectorTextSame('.topbar .demo-label', 'Demo · syntetická data');
        self::assertSelectorTextSame('main #project-timezone', $timezone);
        self::assertSelectorTextSame('main #project-id', $id);
        self::assertSelectorTextNotContains('main', $otherId);
    }
}
