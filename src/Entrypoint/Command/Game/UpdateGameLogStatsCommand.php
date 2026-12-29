<?php declare(strict_types=1);

namespace AdnanMula\Cards\Entrypoint\Command\Game;

use AdnanMula\Cards\Domain\Model\Keyforge\Game\KeyforgeGame;
use AdnanMula\Cards\Domain\Model\Keyforge\Game\KeyforgeGameLog;
use AdnanMula\Cards\Domain\Model\Keyforge\Game\KeyforgeGameRepository;
use AdnanMula\Cards\Domain\Model\Keyforge\User\KeyforgeUserRepository;
use AdnanMula\Criteria\Criteria;
use AdnanMula\Criteria\Filter\Filter;
use AdnanMula\Criteria\Filter\FilterOperator;
use AdnanMula\Criteria\Filter\Filters;
use AdnanMula\Criteria\Filter\FilterType;
use AdnanMula\Criteria\FilterField\FilterField;
use AdnanMula\Criteria\FilterValue\NullFilterValue;
use AdnanMula\Criteria\FilterValue\StringFilterValue;
use AdnanMula\Criteria\Sorting\Order;
use AdnanMula\Criteria\Sorting\OrderType;
use AdnanMula\Criteria\Sorting\Sorting;
use AdnanMula\KeyforgeGameLogParser\Event\EventType;
use AdnanMula\KeyforgeGameLogParser\Game\Game;
use AdnanMula\KeyforgeGameLogParser\Parser\GameLogParser;
use AdnanMula\KeyforgeGameLogParser\Parser\ParseType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'game:log:update', description: 'Recompute and persist denormalized stats on game logs')]
final class UpdateGameLogStatsCommand extends Command
{
    private const int AMOUNT_PER_BATCH = 100;

    private SymfonyStyle $io;

    public function __construct(
        private readonly KeyforgeGameRepository $repository,
        private readonly KeyforgeUserRepository $userRepository,
        private readonly GameLogParser $parser = new GameLogParser(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('game', 'g', InputOption::VALUE_REQUIRED, 'Process a single game log by game id')
            ->addOption('log', 'l', InputOption::VALUE_REQUIRED, 'Process a single game log by game log id')
            ->addOption('firstPlayer', 'f', InputOption::VALUE_NONE, 'Update first player of game from game log')
            ->addOption('dry', 'd', InputOption::VALUE_NONE, 'Dry run');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new SymfonyStyle($input, $output);
        $logId = $input->getOption('log');
        $gameId = $input->getOption('game');
        $firstPlayer = $input->getOption('firstPlayer');
        $dryRun = $input->getOption('dry');

        $filters = [];
        if (null !== $logId) {
            $filters[] = new Filter(new FilterField('log_id'), new StringFilterValue($logId), FilterOperator::EQUAL);
        } elseif (null !== $gameId) {
            $filters[] = new Filter(new FilterField('id'), new StringFilterValue($gameId), FilterOperator::EQUAL);
            $filters[] = new Filter(new FilterField('log_id'), new NullFilterValue(), FilterOperator::IS_NOT_NULL);
        } else {
            $filters[] = new Filter(new FilterField('log_id'), new NullFilterValue(), FilterOperator::IS_NOT_NULL);
        }

        $total = $this->repository->count(new Criteria(
            new Filters(FilterType::AND, ...$filters),
        ));

        $progressBar = new ProgressBar($output, $total);
        $progressBar->start();

        $lastBatchTotal = null;
        $currentTotal = 0;
        $totalUpdated = 0;
        $totalSkipped = 0;
        $batch = 0;

        while (null === $lastBatchTotal || $lastBatchTotal === self::AMOUNT_PER_BATCH) {
            /** @var array<KeyforgeGame> $logs */
            $logs = $this->repository->search(new Criteria(
                new Filters(FilterType::AND, ...$filters),
                $currentTotal,
                self::AMOUNT_PER_BATCH,
                new Sorting(new Order(new FilterField('created_at'), OrderType::ASC)),
            ));

            [$updated, $skipped] = $this->processLogs($logs, $progressBar, $firstPlayer, $dryRun);

            $currentTotal += count($logs);
            $lastBatchTotal = count($logs);
            $totalUpdated += $updated;
            $totalSkipped += $skipped;
            ++$batch;

            if ($this->io->isVerbose()) {
                $this->io->writeln(sprintf('Batch %d: Updated %d log(s), skipped %d', $batch, $updated, $skipped));
            }
        }


        $progressBar->finish();
        $this->io->writeln('');
        $this->io->success(sprintf('Updated %d log(s), skipped %d', $totalUpdated, $totalSkipped));

        return self::SUCCESS;
    }

    /** @param array<KeyforgeGame> $games */
    private function processLogs(array $games, ProgressBar $progressBar, bool $firstPlayer, bool $dryRun): array
    {
        $updated = 0;
        $skipped = 0;

        foreach ($games as $game) {
            if (null === $game->gameLog()->log) {
                ++$skipped;
                $progressBar->advance();

                continue;
            }

            try {
                $parsedGame = $this->parser->execute($game->gameLog()->log, ParseType::ARRAY);
            } catch (\Throwable) {
                ++$skipped;
                $progressBar->advance();

                if ($this->io->isVerbose()) {
                    $this->io->writeln(' | SKIP (parse error) ' . $game->gameLog()->id->value());
                }

                continue;
            }

            $this->updateGameLog($game, $parsedGame, $dryRun);

            if ($firstPlayer) {
                $this->updateFirstPlayer($game, $parsedGame, $dryRun);
            }

            ++$updated;

            $progressBar->advance();

            if ($this->io->isVerbose()) {
                $this->io->writeln(' | ' . $game->gameLog()->id->value());
            }
        }

        return [$updated, $skipped];
    }


    private function updateGameLog(KeyforgeGame $game, Game $parsedGame, bool $dryRun): void
    {
        $winner = $parsedGame->winner();
        $loser = $parsedGame->loser();
        $wt = $winner?->timeline;
        $lt = $loser?->timeline;

        $updatedLog = new KeyforgeGameLog(
            id: $game->gameLog()->id,
            gameId: $game->gameLog()->gameId,
            log: $game->gameLog()->log,
            createdBy: $game->gameLog()->createdBy,
            createdAt: $game->gameLog()->createdAt,
            turns: $winner !== null ? $parsedGame->length : null,
            winnerAmberObtained: $wt?->totalAmberObtained(),
            winnerAmberStolen: $wt?->totalAmberStolen(),
            winnerCardsPlayed: $wt?->totalCardsPlayed(),
            winnerCardsDrawn: $wt?->totalCardsDrawn(),
            winnerCardsDiscarded: $wt?->totalCardsDiscarded(),
            winnerKeysForged: $wt?->filter(EventType::KEY_FORGED)->count(),
            winnerFights: $wt?->filter(EventType::FIGHT)->count(),
            winnerReaps: $wt?->filter(EventType::REAP)->count(),
            winnerExtraTurns: $wt?->totalExtraTurns(),
            loserAmberObtained: $lt?->totalAmberObtained(),
            loserAmberStolen: $lt?->totalAmberStolen(),
            loserCardsPlayed: $lt?->totalCardsPlayed(),
            loserCardsDrawn: $lt?->totalCardsDrawn(),
            loserCardsDiscarded: $lt?->totalCardsDiscarded(),
            loserKeysForged: $lt?->filter(EventType::KEY_FORGED)->count(),
            loserFights: $lt?->filter(EventType::FIGHT)->count(),
            loserReaps: $lt?->filter(EventType::REAP)->count(),
            loserExtraTurns: $lt?->totalExtraTurns(),
            totalAmberObtained: $wt !== null && $lt !== null ? $wt->totalAmberObtained() + $lt->totalAmberObtained() : null,
            totalAmberStolen: $wt !== null && $lt !== null ? $wt->totalAmberStolen() + $lt->totalAmberStolen() : null,
            totalCardsPlayed: $wt !== null && $lt !== null ? $wt->totalCardsPlayed() + $lt->totalCardsPlayed() : null,
            totalCardsDrawn: $wt !== null && $lt !== null ? $wt->totalCardsDrawn() + $lt->totalCardsDrawn() : null,
            totalCardsDiscarded: $wt !== null && $lt !== null ? $wt->totalCardsDiscarded() + $lt->totalCardsDiscarded() : null,
            totalKeysForged: $wt !== null && $lt !== null ? $wt->filter(EventType::KEY_FORGED)->count() + $lt->filter(EventType::KEY_FORGED)->count() : null,
            totalFights: $wt !== null && $lt !== null ? $wt->filter(EventType::FIGHT)->count() + $lt->filter(EventType::FIGHT)->count() : null,
            totalReaps: $wt !== null && $lt !== null ? $wt->filter(EventType::REAP)->count() + $lt->filter(EventType::REAP)->count() : null,
            totalExtraTurns: $wt !== null && $lt !== null ? $wt->totalExtraTurns() + $lt->totalExtraTurns() : null,
        );

        if (false === $dryRun) {
            $this->repository->saveLog($updatedLog);
        }
    }

    private function updateFirstPlayer(KeyforgeGame $game, Game $parsedGame, bool $dryRun): void
    {
        $firstPlayer = $parsedGame->first()?->name;

        if (null === $firstPlayer) {
            if ($this->io->isVerbose()) {
                $this->io->writeln(' | FirstPlayer update SKIPPED: ' . $game->gameLog()->id->value());
            }

            return;
        }

        $users = $this->userRepository->search(new Criteria(
            new Filters(
                FilterType::OR,
                new Filter(new FilterField('id'), new StringFilterValue($game->winner()->value()), FilterOperator::EQUAL),
                new Filter(new FilterField('id'), new StringFilterValue($game->loser()->value()), FilterOperator::EQUAL),
            ),
        ));

        $firstPlayerId = null;
        foreach ($users as $user) {
            if ($user->name() === $firstPlayer) {
                $firstPlayerId = $user->id();
            }
        }

        if (null === $firstPlayerId) {
            if ($this->io->isVerbose()) {
                $this->io->writeln(' | FirstPlayer update SKIPPED: ' . $game->gameLog()->id->value());
            }
        }

        if ($this->io->isVerbose()) {
            $this->io->writeln(' | FirstPlayer update: ' . $game->gameLog()->id->value());
        }

        if (false === $dryRun) {
            $this->repository->save(
                new KeyforgeGame(
                    $game->id(),
                    $game->winner(),
                    $game->loser(),
                    $game->winnerDeck(),
                    $game->loserDeck(),
                    $game->winnerChains(),
                    $game->loserChains(),
                    $firstPlayerId,
                    $game->score(),
                    $game->date(),
                    $game->createdAt(),
                    $game->competition(),
                    $game->notes(),
                    $game->approved(),
                    $game->createdBy(),
                ),
            );
        }
    }
}
