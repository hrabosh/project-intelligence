<?php

declare(strict_types=1);

namespace App\Project;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:project:add', description: 'Založí projekt.')]
final class AddProjectCommand extends Command
{
    public function __construct(private readonly ProjectRepository $projects)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('slug', InputArgument::REQUIRED, 'Slug projektu pro adresu stránky.')
            ->addArgument('name', InputArgument::REQUIRED, 'Zobrazovaný název.')
            ->addArgument('timezone', InputArgument::OPTIONAL, 'Časové pásmo IANA.', Project::DEFAULT_TIMEZONE)
            ->addOption('demo', null, InputOption::VALUE_NONE, 'Označí projekt jako demo.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $project = new Project(
                Uuid::v4()->toRfc4122(),
                (string) $input->getArgument('slug'),
                trim((string) $input->getArgument('name')),
                (string) $input->getArgument('timezone'),
                (bool) $input->getOption('demo'),
            );
        } catch (\InvalidArgumentException $error) {
            $io->error($error->getMessage());

            return Command::INVALID;
        }

        try {
            $this->projects->add($project);
        } catch (UniqueConstraintViolationException) {
            $io->error('Projekt s tímto slugem už existuje.');

            return Command::FAILURE;
        }

        $io->success(sprintf('Projekt %s byl založen (%s).', $project->slug, $project->id));

        return Command::SUCCESS;
    }
}
