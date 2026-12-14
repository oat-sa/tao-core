<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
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

use Laminas\ServiceManager\ServiceLocatorAwareInterface;
use Laminas\ServiceManager\ServiceLocatorAwareTrait;
use oat\oatbox\action\Action;
use oat\oatbox\reporting\Report;
use oat\tao\model\resources\Service\BulkMoveAllService;
use Throwable;

class BulkMoveAll implements Action, ServiceLocatorAwareInterface
{
    use ServiceLocatorAwareTrait;

    public const PARAM_IDS = 'ids';
    public const PARAM_DESTINATION = 'destinationClassUri';
    public const PARAM_ACL_MODE = 'aclMode';

    public function __invoke($params): Report
    {
        try {
            $result = $this->getBulkMoveAllService()->moveAll(
                $params[self::PARAM_IDS],
                $params[self::PARAM_DESTINATION],
                $params[self::PARAM_ACL_MODE] ?? null
            );

            $message = __('Moved %d of %d resources.', $result['succeeded'], $result['processed']);
            $report = $result['failed']
                ? Report::createError($message)
                : Report::createSuccess($message);

            foreach ($result['failures'] as $failure) {
                $report->add(Report::createError(sprintf('%s: %s', $failure['id'], $failure['message'])));
            }

            return $report;
        } catch (Throwable $exception) {
            return Report::createError(__('Failed to move resources: %s', $exception->getMessage()));
        }
    }

    private function getBulkMoveAllService(): BulkMoveAllService
    {
        return $this->getServiceLocator()->getContainer()->get(BulkMoveAllService::class);
    }
}
