<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\Registry;

use Throwable;

/** Read-only page plus guarded, delegated local warehouse actions. */
final class WarehouseRegistryScreen
{
    /** @var WarehouseRegistryReader */ private $reader;
    /** @var WarehouseRegistryActionController */ private $actions;
    /** @var WarehouseRegistryPageRenderer */ private $renderer;
    /** @var WarehouseRegistryQueryParser */ private $queryParser;

    public function __construct(
        WarehouseRegistryReader $reader,
        WarehouseRegistryActionController $actions,
        WarehouseRegistryPageRenderer $renderer,
        ?WarehouseRegistryQueryParser $queryParser = null
    ) {
        $this->reader = $reader;
        $this->actions = $actions;
        $this->renderer = $renderer;
        $this->queryParser = $queryParser ?? new WarehouseRegistryQueryParser();
    }

    /** @param array<string,mixed> $query */
    public function render(array $query): void
    {
        $error = null;
        try {
            $filters = $this->queryParser->parse($query);
        } catch (Throwable $exception) {
            $filters = new WarehouseRegistryFilters();
            $error = 'invalid_filters';
        }
        try {
            $page = $this->reader->read($filters);
        } catch (Throwable $exception) {
            $page = new WarehouseRegistryPage([], $filters->page(), $filters->pageSize(), 0);
            $error = 'load_failed';
        }
        $notice = isset($query['ydwc_result']) && is_string($query['ydwc_result'])
            ? $query['ydwc_result']
            : $error;
        $this->renderer->render($page, $filters, $notice);
    }

    /** @param array<string,mixed> $request */
    public function mutate(array $request): string
    {
        $result = $this->actions->execute($request);
        if (! $result->isAuthorized()) {
            return 'forbidden';
        }
        if (null !== $result->errorCode()) {
            return $result->errorCode();
        }

        return $result->wasPerformed() ? 'updated' : 'not_changed';
    }
}
