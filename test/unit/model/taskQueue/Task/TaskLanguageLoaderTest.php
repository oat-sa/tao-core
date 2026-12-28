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
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA.
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\tao\test\unit\model\taskQueue\Task;

use common_session_AnonymousSession;
use common_session_Session;
use common_session_SessionManager;
use oat\generis\test\ServiceManagerMockTrait;
use oat\oatbox\user\UserLanguageServiceInterface;
use oat\tao\model\taskQueue\Task\TaskInterface;
use oat\tao\model\taskQueue\Task\TaskLanguageLoader;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TaskLanguageLoaderTest extends TestCase
{
    use ServiceManagerMockTrait;

    private TestableTaskLanguageLoader $subject;
    private UserLanguageServiceInterface|MockObject $userLanguageServiceMock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userLanguageServiceMock = $this->createMock(UserLanguageServiceInterface::class);

        $this->subject = new TestableTaskLanguageLoader();
        $this->subject->setServiceLocator(
            $this->getServiceManagerMock([
                UserLanguageServiceInterface::SERVICE_ID => $this->userLanguageServiceMock,
            ])
        );
    }

    protected function tearDown(): void
    {
        common_session_SessionManager::startSession(new common_session_AnonymousSession());

        parent::tearDown();
    }

    public function testResolveLanguageUsesSessionLanguageWhenNotEmpty(): void
    {
        common_session_SessionManager::startSession($this->createSession('fr-FR'));

        $this->userLanguageServiceMock
            ->expects($this->never())
            ->method('getDefaultLanguage');

        $this->assertSame('fr-FR', $this->subject->resolveLanguageForTest($this->createTask('owner-uri')));
    }

    public function testResolveLanguageTrimsSessionLanguage(): void
    {
        common_session_SessionManager::startSession($this->createSession(' ja-JP '));

        $this->userLanguageServiceMock
            ->expects($this->never())
            ->method('getDefaultLanguage');

        $this->assertSame('ja-JP', $this->subject->resolveLanguageForTest($this->createTask('owner-uri')));
    }

    public function testResolveLanguageFallsBackToDefaultLanguageWhenSessionLanguageIsEmpty(): void
    {
        common_session_SessionManager::startSession($this->createSession(''));

        $this->userLanguageServiceMock
            ->method('getDefaultLanguage')
            ->willReturn(DEFAULT_LANG);

        $this->assertSame(DEFAULT_LANG, $this->subject->resolveLanguageForTest($this->createTask('owner-uri')));
    }

    public function testResolveLanguageFallsBackToDefaultLanguageWhenSessionLanguageIsWhitespace(): void
    {
        common_session_SessionManager::startSession($this->createSession('   '));

        $this->userLanguageServiceMock
            ->method('getDefaultLanguage')
            ->willReturn(DEFAULT_LANG);

        $this->assertSame(DEFAULT_LANG, $this->subject->resolveLanguageForTest($this->createTask('owner-uri')));
    }

    public function testResolveLanguageDoesNotThrowWhenSessionLanguageIsEmpty(): void
    {
        $sessionMock = $this->createMock(common_session_Session::class);
        $sessionMock->method('getInterfaceLanguage')->willReturn(null);
        common_session_SessionManager::startSession($sessionMock);

        $this->userLanguageServiceMock
            ->method('getDefaultLanguage')
            ->willReturn(DEFAULT_LANG);

        $this->assertSame(DEFAULT_LANG, $this->subject->resolveLanguageForTest($this->createTask('owner-uri')));
    }

    public function testResolveLanguageUsesDefaultLanguageWhenTaskHasNoOwner(): void
    {
        $sessionMock = $this->createMock(common_session_Session::class);
        $sessionMock
            ->expects($this->never())
            ->method('getInterfaceLanguage')
            ->willReturn('fr-FR');
        common_session_SessionManager::startSession($sessionMock);

        $this->userLanguageServiceMock
            ->expects($this->once())
            ->method('getDefaultLanguage')
            ->willReturn(DEFAULT_LANG);

        $this->assertSame(DEFAULT_LANG, $this->subject->resolveLanguageForTest($this->createTask(null)));
    }

    private function createTask(?string $owner): TaskInterface
    {
        $taskMock = $this->createMock(TaskInterface::class);
        $taskMock->method('getOwner')->willReturn($owner);

        return $taskMock;
    }

    private function createSession(string $language): common_session_Session
    {
        $sessionMock = $this->createMock(common_session_Session::class);
        $sessionMock->method('getInterfaceLanguage')->willReturn($language);

        return $sessionMock;
    }
}

class TestableTaskLanguageLoader extends TaskLanguageLoader
{
    public function resolveLanguageForTest(TaskInterface $task): string
    {
        return $this->resolveLanguage($task);
    }
}
