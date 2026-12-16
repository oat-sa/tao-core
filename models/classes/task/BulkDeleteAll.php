<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 31 Milk St # 960789 Boston, MA 02196 USA.
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\tao\model\task;

use oat\oatbox\extension\AbstractAction;
use oat\oatbox\reporting\Report;
use oat\tao\model\resources\Service\BulkDeleteAllService;
use Throwable;

class BulkDeleteAll extends AbstractAction
{
    public const PARAM_IDS = 'ids';
    public const PARAM_CLASS_IDS = 'classIds';

    public function __invoke($params): Report
    {
        try {
            return $this->createReport($this->getBulkDeleteAllService()->deleteAll(
                $params[self::PARAM_IDS],
                $params[self::PARAM_CLASS_IDS] ?? []
            ));
        } catch (Throwable $exception) {
            return Report::createError(__('Failed to delete resources: %s', $exception->getMessage()));
        }
    }

    private function createReport(array $result): Report
    {
        $message = __('Deleted %d of %d resources.', $result['succeeded'], $result['processed']);
        $report = $result['failed'] === 0 ? Report::createSuccess($message) : Report::createError($message);
        foreach ($result['failures'] as $failure) {
            $report->add(Report::createError(sprintf('%s: %s', $failure['id'], $failure['message'])));
        }

        return $report;
    }

    private function getBulkDeleteAllService(): BulkDeleteAllService
    {
        return $this->getServiceManager()->getContainer()->get(BulkDeleteAllService::class);
    }
}
