<?php

declare(strict_types=1);

namespace App\Tests;

use App\Ga4\CollectGa4;
use App\Ga4\CollectGa4Handler;
use App\Ga4\Ga4Client;
use App\Ga4\Ga4Store;
use App\Google\GoogleReadApi;
use App\Operations\BetterStackClient;
use App\Operations\CollectOperations;
use App\Operations\CollectOperationsHandler;
use App\Operations\OperationsStore;
use App\Project\Project;
use App\Project\ProjectRepository;
use App\SearchConsole\CollectSearchConsole;
use App\SearchConsole\CollectSearchConsoleHandler;
use App\SearchConsole\SearchConsoleClient;
use App\SearchConsole\SearchConsoleImport;
use App\SearchConsole\SearchConsoleStore;
use App\Source\CredentialVault;
use App\Source\SourceProvider;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

final class SourceSettingsFlowTest extends WebTestCase
{
    private KernelBrowser $browser;
    private Connection $db;
    private CredentialVault $vault;
    private MockClock $clock;
    /** @var list<Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->db = self::getContainer()->get(Connection::class);
        $this->vault = new CredentialVault($this->db, str_repeat('a', 64));
        $this->clock = new MockClock('2026-12-01T10:00:00Z');
    }

    protected function tearDown(): void
    {
        foreach ($this->projects as $project) {
            foreach (['operations_run', 'search_console_run', 'ga4_run', 'better_stack_connection', 'search_console_connection',
                'ga4_connection', 'source_credential'] as $table
            ) {
                $this->db->delete($table, ['project_id' => $project->id]);
            }
            $this->db->delete('project', ['id' => $project->id]);
        }
        parent::tearDown();
    }

    public function testAdminConfiguresAllSourcesAndTheWorkersUseTheProjectCredentials(): void
    {
        $project = $this->project();
        $path = '/projects/'.$project->slug.'/sources';
        $this->login($path);
        $this->browser->submitForm('Uložit Better Stack', ['monitors' => '42, 43', 'api_token' => 'fixture-monitor-token']);
        self::assertResponseRedirects($path.'#better-stack', 303);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'Nastavení uloženo');
        self::assertSelectorTextContains('#better-stack', 'Čeká na první import');
        $this->browser->submitForm('Uložit Search Console', [
            'property' => 'sc-domain:example.org', 'type' => 'web', 'country' => 'CZE',
            'client_id' => 'fixture-search-client', 'client_secret' => 'fixture-search-secret', 'refresh_token' => 'fixture-search-refresh',
        ]);
        self::assertResponseRedirects($path.'#search-console', 303);
        $this->browser->followRedirect();
        $this->browser->submitForm('Uložit Google Analytics 4', [
            'property' => '123456789', 'timezone' => 'Europe/Prague', 'events' => 'sign_up, trial_started',
            'client_id' => 'fixture-ga4-client', 'client_secret' => 'fixture-ga4-secret', 'refresh_token' => 'fixture-ga4-refresh',
        ]);
        self::assertResponseRedirects($path.'#ga4', 303);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('#ga4', 'Přístupové údaje jsou uložené v aplikaci');
        $html = (string) $this->browser->getResponse()->getContent();
        foreach (['fixture-monitor-token', 'fixture-search-client', 'fixture-search-secret', 'fixture-search-refresh',
            'fixture-ga4-client', 'fixture-ga4-secret', 'fixture-ga4-refresh'] as $secret
        ) {
            self::assertStringNotContainsString($secret, $html);
        }

        $rows = $this->db->fetchAllAssociative('SELECT source, ciphertext FROM source_credential WHERE project_id = ?', [$project->id]);
        self::assertCount(3, $rows);
        foreach ($rows as $row) {
            self::assertStringStartsWith('v1:', $row['ciphertext']);
            self::assertStringNotContainsString('fixture-', $row['ciphertext']);
        }

        $jobs = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $job) use (&$jobs): Envelope {
            $jobs[] = $job;

            return new Envelope($job);
        });
        $operations = new OperationsStore($this->db, $this->clock);
        $search = new SearchConsoleStore($this->db, $this->clock);
        $ga4 = new Ga4Store($this->db, $this->clock);
        self::assertTrue($operations->enqueue($project, $this->clock->now(), $bus));
        self::assertTrue($search->enqueue($project->id, '2026-11-27', null, $bus));
        self::assertTrue($ga4->enqueue($project->id, null, $bus));
        self::assertInstanceOf(CollectOperations::class, $jobs[0]);
        self::assertInstanceOf(CollectSearchConsole::class, $jobs[1]);
        self::assertInstanceOf(CollectGa4::class, $jobs[2]);

        $operationsHttp = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('https://incidents.betterstack.com/api/v2/monitors/42', $url);
            self::assertContains('Authorization: Bearer fixture-monitor-token', $options['headers']);

            return new MockResponse('{}', ['http_code' => 401]);
        });
        (new CollectOperationsHandler($operations, new BetterStackClient($operationsHttp, $this->clock), $this->clock, $this->vault))($jobs[0]);
        $searchHttp = self::oauthFixture('search');
        $searchImporter = new SearchConsoleImport(new SearchConsoleClient($searchHttp, $this->clock));
        (new CollectSearchConsoleHandler($search, $searchImporter, $this->clock, $this->vault))($jobs[1]);
        $ga4Http = self::oauthFixture('ga4');
        $ga4Client = new Ga4Client(new GoogleReadApi($ga4Http, $this->clock));
        (new CollectGa4Handler($ga4, $ga4Client, $this->clock, $this->vault))($jobs[2]);
        self::assertSame(1, $operationsHttp->getRequestsCount());
        self::assertSame(1, $searchHttp->getRequestsCount());
        self::assertSame(1, $ga4Http->getRequestsCount());
        self::assertSame('configuration', $search->dashboard($project)['attempt']['outcome']);
        self::assertSame('configuration', $ga4->dashboard($project)['attempt']['outcome']);
        $this->browser->request('GET', $path);
        self::assertSelectorTextContains('#better-stack', 'Chyba nastavení nebo přístupu');

        $original = $operations->configuration($project->id);
        $this->browser->submitForm('Uložit Better Stack', ['monitors' => '42, 43', 'api_token' => '']);
        self::assertResponseRedirects($path.'#better-stack', 303);
        self::assertSame($original['generation'], $operations->configuration($project->id)['generation']);
        $this->browser->followRedirect();
        $this->browser->submitForm('Uložit Better Stack', ['monitors' => '42, 43', 'api_token' => 'replacement-fixture-token']);
        self::assertResponseRedirects($path.'#better-stack', 303);
        $replacement = $operations->configuration($project->id);
        self::assertNotSame($original['generation'], $replacement['generation']);
        self::assertNull($this->vault->readManaged($project->id, SourceProvider::BetterStack, $original['token_env']));
        self::assertSame('replacement-fixture-token', $this->vault->readManaged($project->id, SourceProvider::BetterStack, $replacement['token_env']));

        $operations->configure($project, ['42', '43'], 'BETTER_STACK_LEGACY');
        $this->browser->followRedirect();
        $token = (string) $this->browser->getCrawler()->filter('#better-stack [name="_token"]')->attr('value');
        $this->browser->request('POST', $path.'/better-stack', [
            '_token' => $token, 'monitors' => '42, 43', 'api_token' => '',
        ]);
        self::assertResponseRedirects($path.'#better-stack', 303);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Vyplňte přístupové údaje');
        self::assertSame('BETTER_STACK_LEGACY', $operations->configuration($project->id)['token_env']);
    }

    public function testAuthenticationCsrfAndVaultContextProtectProjectCredentials(): void
    {
        $first = $this->project();
        $second = $this->project();
        $demo = $this->project(true);
        $path1 = '/projects/'.$first->slug.'/sources';
        $path2 = '/projects/'.$second->slug.'/sources';
        $this->browser->request('POST', $path1.'/better-stack');
        self::assertResponseRedirects('/login');
        $this->login($path1);
        $token = (string) $this->browser->getCrawler()->filter('#better-stack [name="_token"]')->attr('value');
        $this->browser->request('POST', $path2.'/better-stack', [
            '_token' => $token, 'monitors' => '42', 'api_token' => 'should-not-be-saved',
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->browser->request('POST', $path1.'/ga4', ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        $this->browser->request('GET', '/projects/'.$demo->slug.'/sources');
        self::assertResponseStatusCodeSame(404);
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM source_credential WHERE project_id IN (?, ?, ?)', [$first->id, $second->id, $demo->id]));

        $reference = CredentialVault::newReference();
        $this->vault->save($first->id, SourceProvider::BetterStack, $reference, 'synthetic-isolated-token');
        $row = $this->db->fetchAssociative('SELECT reference, ciphertext FROM source_credential WHERE project_id = ?', [$first->id]);
        $this->db->insert('source_credential', $row + ['project_id' => $second->id, 'source' => 'better-stack']);
        $this->db->insert('source_credential', $row + ['project_id' => $first->id, 'source' => 'ga4']);
        self::assertNull($this->vault->readManaged($second->id, SourceProvider::BetterStack, $reference));
        self::assertNull($this->vault->readManaged($first->id, SourceProvider::Ga4, $reference));
        self::assertNull((new CredentialVault($this->db, str_repeat('b', 64)))->readManaged($first->id, SourceProvider::BetterStack, $reference));
        self::assertSame('synthetic-isolated-token', $this->vault->readManaged($first->id, SourceProvider::BetterStack, $reference));
    }

    public function testInvalidOAuthSubmissionKeepsLegacyConfigurationAndDoesNotEchoSecrets(): void
    {
        $project = $this->project();
        $search = new SearchConsoleStore($this->db, $this->clock);
        $search->configure($project, 'sc-domain:example.org', 'SEARCH_CONSOLE_LEGACY', 'web', []);
        $path = '/projects/'.$project->slug.'/sources';
        $this->login($path);
        self::assertSelectorTextContains('#search-console', 'Přístup se načítá z prostředí');
        $token = (string) $this->browser->getCrawler()->filter('#search-console [name="_token"]')->attr('value');
        $this->browser->request('POST', $path.'/search-console', [
            '_token' => $token, 'property' => 'sc-domain:other.example', 'type' => 'web', 'client_secret' => 'incomplete-fixture-secret',
        ]);
        self::assertResponseRedirects($path.'#search-console', 303);
        $this->browser->followRedirect();
        self::assertSelectorExists('#search-console details[open]');
        self::assertSelectorTextContains('#search-console [role="alert"]', 'všechna tři pole OAuth');
        self::assertStringNotContainsString('incomplete-fixture-secret', (string) $this->browser->getResponse()->getContent());
        self::assertSame('SEARCH_CONSOLE_LEGACY', $search->connection($project->id)['credential_env']);
        self::assertSame('sc-domain:example.org', $search->connection($project->id)['property']);
    }

    public function testLegacySourceFailurePointsToWorkerWhenEditingIsUnavailable(): void
    {
        $project = $this->project();
        $operations = new OperationsStore($this->db, $this->clock);
        $operations->configure($project, ['42'], 'BETTER_STACK_LEGACY');
        $this->db->insert('operations_run', [
            'project_id' => $project->id,
            'generation' => $operations->configuration($project->id)['generation'],
            'scheduled_at' => '2026-12-01T10:00:00Z',
            'finished_at' => '2026-12-01T10:00:01Z',
            'outcome' => 'configuration',
        ]);

        $this->browser->disableReboot();
        self::getContainer()->set(CredentialVault::class, new CredentialVault($this->db, ''));
        $this->login('/projects/'.$project->slug.'/sources');
        self::assertSelectorTextContains('#better-stack', 'Přístup se načítá z prostředí.');
        self::assertSelectorTextContains('#better-stack', 'Zkontrolujte přístup v konfiguraci workeru.');
        self::assertSelectorNotExists('#better-stack form');
    }

    private static function oauthFixture(string $provider): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use ($provider): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://oauth2.googleapis.com/token', $url);
            parse_str($options['body'], $body);
            self::assertSame('fixture-'.$provider.'-client', $body['client_id']);
            self::assertSame('fixture-'.$provider.'-secret', $body['client_secret']);
            self::assertSame('fixture-'.$provider.'-refresh', $body['refresh_token']);

            return new MockResponse('{"error":"invalid_grant"}', ['http_code' => 400]);
        });
    }

    private function project(bool $demo = false): Project
    {
        $id = Uuid::v4()->toRfc4122();
        $project = new Project($id, 'source-fixture-'.$id, 'Fixture source', 'Europe/Prague', $demo);
        self::getContainer()->get(ProjectRepository::class)->add($project);
        $this->projects[] = $project;

        return $project;
    }

    private function login(string $path): void
    {
        $this->browser->request('GET', $path);
        self::assertResponseRedirects('/login');
        $this->browser->followRedirect();
        $this->browser->submitForm('Přihlásit se', ['_username' => 'admin', '_password' => 'local-test-password']);
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
    }
}
