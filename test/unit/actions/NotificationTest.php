<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA.
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\tao\test\unit\actions;

use common_exception_NotFound;
use core_kernel_classes_Resource;
use GuzzleHttp\Psr7\Response;
use oat\tao\model\notification\Notification;
use oat\tao\model\notification\NotificationServiceInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use tao_actions_Notification;
use tao_models_classes_UserService;
use Zend\ServiceManager\ServiceLocatorInterface;

class NotificationTest extends TestCase
{
    private const NOTIFICATION_ID = '123';
    private const RECIPIENT = 'urn:test:recipient';

    private tao_actions_Notification&MockObject $controller;
    private NotificationServiceInterface&MockObject $notifications;
    private tao_models_classes_UserService&MockObject $users;
    private Notification $notification;

    protected function setUp(): void
    {
        $this->notification = new Notification(
            self::RECIPIENT,
            'Example title',
            'Example message',
            'urn:test:sender',
            'Example sender',
            self::NOTIFICATION_ID
        );
        $this->notifications = $this->createMock(NotificationServiceInterface::class);
        $this->users = $this->createMock(tao_models_classes_UserService::class);
        $services = $this->createMock(ServiceLocatorInterface::class);
        $services->method('get')->willReturnMap([
            [NotificationServiceInterface::SERVICE_ID, $this->notifications],
            [tao_models_classes_UserService::SERVICE_ID, $this->users],
        ]);

        $this->controller = $this->getMockBuilder(tao_actions_Notification::class)
            ->onlyMethods(['hasRequestParameter', 'getRequestParameter', 'returnJson'])
            ->getMock();
        $this->controller->setServiceLocator($services);
        $this->controller->setResponse(new Response());
        $this->controller->method('hasRequestParameter')->with('id')->willReturn(true);
        $this->controller->method('getRequestParameter')->with('id')->willReturn(self::NOTIFICATION_ID);
    }

    public function testGetDetailReturnsNotificationToRecipient(): void
    {
        $this->users->method('getCurrentUser')->willReturn(new core_kernel_classes_Resource(self::RECIPIENT));
        $this->notifications->expects(self::once())->method('getNotification')->with(self::NOTIFICATION_ID)
            ->willReturn($this->notification);
        $this->controller->expects(self::once())->method('returnJson')->with($this->notification);

        $this->controller->getDetail();
    }

    /** @dataProvider inaccessibleNotificationProvider */
    public function testGetDetailReturnsEmptyNotFoundForInaccessibleNotification(
        ?string $userUri,
        bool $notificationExists
    ): void {
        $this->users->method('getCurrentUser')->willReturn(
            $userUri === null ? null : new core_kernel_classes_Resource($userUri)
        );
        $lookup = $this->notifications->expects(self::once())->method('getNotification')->with(self::NOTIFICATION_ID);
        if ($notificationExists) {
            $lookup->willReturn($this->notification);
        } else {
            $lookup->willThrowException(new common_exception_NotFound('Backend lookup failed'));
        }
        $this->controller->expects(self::never())->method('returnJson');

        $response = $this->controller->getDetail();

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    public static function inaccessibleNotificationProvider(): array
    {
        return [
            'different recipient' => ['urn:test:other-user', true],
            'missing notification' => [self::RECIPIENT, false],
            'no current user' => [null, true],
        ];
    }
}
