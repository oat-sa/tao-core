<?php

/**
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License, version 2.
 *
 * Copyright (c) 2026 Open Assessment Technologies SA.
 */

declare(strict_types=1);

namespace oat\tao\model\task;

use Laminas\ServiceManager\ServiceLocatorAwareInterface;
use Laminas\ServiceManager\ServiceLocatorAwareTrait;
use oat\oatbox\action\Action;
use oat\oatbox\reporting\Report;
use oat\tao\model\resources\Service\BulkInstanceCopyService;
use Throwable;

class BulkInstanceCopyTask implements Action, ServiceLocatorAwareInterface
{
    use ServiceLocatorAwareTrait;

    public const PARAM_IDS = 'ids';
    public const PARAM_DESTINATION = 'destinationClassUri';
    public const PARAM_ACL_MODE = 'aclMode';

    public function __invoke($params): Report
    {
        try {
            $result = $this->getCopyService()->copyAllAsync(
                $params[self::PARAM_IDS],
                $params[self::PARAM_DESTINATION],
                $params[self::PARAM_ACL_MODE] ?? null
            );

            $message = __('Copied %d of %d resources.', $result['succeeded'], $result['processed']);
            $report = $result['failed']
                ? Report::createError($message)
                : Report::createSuccess($message);

            foreach ($result['failures'] as $failure) {
                $report->add(Report::createError(sprintf('%s: %s', $failure['id'], $failure['message'])));
            }

            return $report;
        } catch (Throwable $exception) {
            return Report::createError(__('Failed to copy resources: %s', $exception->getMessage()));
        }
    }

    private function getCopyService(): BulkInstanceCopyService
    {
        return $this->getServiceLocator()->getContainer()->get(BulkInstanceCopyService::class);
    }
}
