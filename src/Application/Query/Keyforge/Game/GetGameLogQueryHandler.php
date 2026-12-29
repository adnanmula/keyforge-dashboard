<?php declare(strict_types=1);

namespace AdnanMula\Cards\Application\Query\Keyforge\Game;

use AdnanMula\Cards\Domain\Model\Keyforge\Game\KeyforgeGameLog;
use AdnanMula\Cards\Domain\Model\Keyforge\Game\KeyforgeGameRepository;
use AdnanMula\Criteria\Criteria;
use AdnanMula\Criteria\Filter\Filter;
use AdnanMula\Criteria\Filter\FilterOperator;
use AdnanMula\Criteria\Filter\Filters;
use AdnanMula\Criteria\Filter\FilterType;
use AdnanMula\Criteria\FilterField\FilterField;
use AdnanMula\Criteria\FilterValue\StringFilterValue;

final readonly class GetGameLogQueryHandler
{
    public function __construct(
        private KeyforgeGameRepository $repository,
    ) {}

    public function __invoke(GetGameLogQuery $query): ?KeyforgeGameLog
    {
        $game = $this->repository->searchOne(new Criteria(new Filters(
            FilterType::AND,
            new Filter(new FilterField('log_id'), new StringFilterValue($query->id->value()), FilterOperator::EQUAL),
        )));

        return $game->gameLog();
    }
}
