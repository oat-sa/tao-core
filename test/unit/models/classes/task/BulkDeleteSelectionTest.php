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

namespace oat\tao\test\unit\model\task;

use oat\generis\test\ServiceManagerMockTrait;
use oat\oatbox\reporting\Report;
use oat\tao\model\resources\Service\BulkDeleteAllService;
use oat\tao\model\task\BulkDeleteSelection;
use PHPUnit\Framework\TestCase;

class BulkDeleteSelectionTest extends TestCase
{
    use ServiceManagerMockTrait;

    /** @dataProvider outcomeProvider */
    public function testReportCoversCompleteSelection(array $result, string $type, string $message): void
    {
        $service = $this->createMock(BulkDeleteAllService::class);
        $service->expects($this->once())->method('deleteSelection')
            ->with(['one'], ['class'], 'trusted-root')->willReturn($result);
        $action = new BulkDeleteSelection();
        $action->setServiceLocator($this->getServiceManagerMock([BulkDeleteAllService::class => $service]));

        $report = $action(['resourceIds' => ['one'], 'classIds' => ['class'], 'rootClassUri' => 'trusted-root']);

        $this->assertSame($type, $report->getType());
        $this->assertSame($message, $report->getMessage());
        $this->assertSame($type === Report::TYPE_ERROR, $report->containsError());
        $this->assertCount(count($result['failures']), $report->getChildren());
        foreach ($report->getChildren() as $error) {
            $this->assertSame('one: Permission denied', $error->getMessage());
        }
    }

    public function outcomeProvider(): array
    {
        return [
            'all successful' => [
                ['processed' => 2, 'succeeded' => 2, 'failed' => 0, 'failures' => []],
                Report::TYPE_SUCCESS,
                'Deleted 2 of 2 resources.',
            ],
            'mixed successful and denied' => [
                ['processed' => 2, 'succeeded' => 1, 'failed' => 1,
                    'failures' => [['id' => 'one', 'message' => 'Permission denied']]],
                Report::TYPE_WARNING,
                'Deleted 1 of 2 resources.',
            ],
            'all denied' => [
                ['processed' => 1, 'succeeded' => 0, 'failed' => 1,
                    'failures' => [['id' => 'one', 'message' => 'Permission denied']]],
                Report::TYPE_ERROR,
                'Deleted 0 of 1 resources.',
            ],
        ];
    }
}
