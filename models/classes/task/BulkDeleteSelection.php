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
use oat\tao\model\taskQueue\Task\TaskAwareInterface;
use oat\tao\model\taskQueue\Task\TaskAwareTrait;
use Throwable;

/**
 * Task action that executes the complete resource and class selection.
 */
class BulkDeleteSelection extends AbstractAction implements TaskAwareInterface
{
    use TaskAwareTrait;

    /**
     * Execute the current resource deletion batch.
     *
     * @param array<string,mixed>|BulkDeleteResourcesParams $params
     */
    public function __invoke($params): Report
    {
        try {
            $result = $this->getBulkDeleteAllService()->deleteSelection(
                $params['resourceIds'] ?? [],
                $params['classIds'] ?? [],
                $params['rootClassUri']
            );

            return $this->createReport($result);
        } catch (Throwable $exception) {
            return Report::createError(__('Failed to delete resources: %s', $exception->getMessage()));
        }
    }

    /**
     * Create a task report from deletion result counters and failures.
     *
     * @param array{processed:int,succeeded:int,failed:int,failures:array<int,array{id:string,message:string}>} $result
     */
    private function createReport(array $result): Report
    {
        $message = __('Deleted %d of %d resources.', $result['succeeded'], $result['processed']);
        $partialSuccess = $result['succeeded'] > 0 && $result['failed'] > 0;
        if ($result['failed'] === 0) {
            $report = Report::createSuccess($message);
        } elseif ($partialSuccess) {
            $report = Report::createWarning($message);
        } else {
            $report = Report::createError($message);
        }
        foreach ($result['failures'] as $failure) {
            $reason = sprintf('%s: %s', $failure['id'], $failure['message']);
            $report->add($partialSuccess ? Report::createWarning($reason) : Report::createError($reason));
        }

        return $report;
    }

    /**
     * Get the bulk delete service from the PSR container.
     */
    private function getBulkDeleteAllService(): BulkDeleteAllService
    {
        return $this->getServiceManager()->getContainer()->get(BulkDeleteAllService::class);
    }
}
