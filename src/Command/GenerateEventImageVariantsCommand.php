<?php

namespace App\Command;

use App\Entity\EventImage;
use App\Repository\EventImageRepository;
use App\Service\Event\EventImages;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Génère les versions optimisées (thumbnail / medium / large) des images
 * d'événement qui n'en ont pas encore : images envoyées avant leur
 * introduction. Sans elles, l'API n'expose pas l'image.
 *
 *   php bin/console app:event-images:variants          # images sans versions
 *   php bin/console app:event-images:variants --all    # toutes (après un changement de tailles)
 *
 * Idempotente. Une image dont l'original est absent du bucket est signalée et
 * laissée telle quelle.
 */
#[AsCommand(name: 'app:event-images:variants', description: 'Génère les versions optimisées des images d’événement')]
final class GenerateEventImageVariantsCommand extends Command
{
    public function __construct(
        private readonly EventImageRepository $repository,
        private readonly EventImages $images,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('all', null, InputOption::VALUE_NONE, 'Régénère aussi les images qui ont déjà leurs versions');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $qb = $this->repository->createQueryBuilder('i')->orderBy('i.id');
        if (!$input->getOption('all')) {
            $qb->where('i.variants IS NULL');
        }
        /** @var list<EventImage> $images */
        $images = $qb->getQuery()->getResult();

        if ([] === $images) {
            $io->success('Aucune image à traiter.');

            return Command::SUCCESS;
        }

        $done = 0;
        $failed = [];
        foreach ($io->progressIterate($images) as $image) {
            try {
                $this->images->regenerateVariants($image);
                $this->em->flush();
                ++$done;
            } catch (\Throwable $e) {
                $failed[] = [$image->getId(), $image->getStorageKey(), $e->getMessage()];
            }
        }

        if ([] !== $failed) {
            $io->warning(sprintf('%d image(s) non traitée(s) :', count($failed)));
            $io->table(['id', 'clé de l’original', 'erreur'], $failed);
        }
        $io->success(sprintf('%d image(s) traitée(s).', $done));

        return [] === $failed ? Command::SUCCESS : Command::FAILURE;
    }
}
