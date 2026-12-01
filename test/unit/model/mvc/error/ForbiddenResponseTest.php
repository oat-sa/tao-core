<?php

declare(strict_types=1);

namespace oat\tao\test\unit\model\mvc\error;

use common_session_Session;
use common_session_SessionManager;
use GuzzleHttp\Psr7\Response;
use oat\tao\model\http\formatter\ResponseFormatter;
use oat\tao\model\http\HttpJsonResponseTrait;
use oat\tao\model\mvc\error\AjaxResponse;
use oat\tao\model\mvc\error\JsonResponse;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class ForbiddenResponseTest extends TestCase
{
    private ReflectionProperty $sessionProperty;
    private $previousSession;
    private ?string $previousRequestMethod;

    protected function setUp(): void
    {
        $this->previousRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        if (!defined('TAO_VERSION')) {
            define('TAO_VERSION', 'test');
        }
        $this->sessionProperty = new ReflectionProperty(common_session_SessionManager::class, 'session');
        $this->sessionProperty->setAccessible(true);
        $this->previousSession = $this->sessionProperty->getValue();
    }

    protected function tearDown(): void
    {
        $this->sessionProperty->setValue(null, $this->previousSession);
        if ($this->previousRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->previousRequestMethod;
        }
    }

    public function responseProvider(): array
    {
        return [
            'authenticated AJAX denial' => [AjaxResponse::class, true, 403],
            'expired AJAX session' => [AjaxResponse::class, false, 403],
            'authenticated JSON denial' => [JsonResponse::class, true, 403],
            'expired JSON session' => [JsonResponse::class, false, 403],
            'unrelated AJAX error' => [AjaxResponse::class, true, 400],
            'unrelated JSON error' => [JsonResponse::class, true, 400],
            'authenticated REST denial' => [ForbiddenRestResponseFixture::class, true, 403],
            'expired REST session' => [ForbiddenRestResponseFixture::class, false, 403],
            'unrelated REST error' => [ForbiddenRestResponseFixture::class, true, 400],
        ];
    }

    /**
     * @dataProvider responseProvider
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testForbiddenResponseDiscriminatesSessionState(
        string $renderer,
        bool $authenticated,
        int $status
    ): void {
        $session = $this->createMock(common_session_Session::class);
        $session->method('getUserUri')->willReturn($authenticated ? 'urn:test:author' : null);
        common_session_SessionManager::startSession($session);

        if ($renderer === ForbiddenRestResponseFixture::class) {
            $response = (new ForbiddenRestResponseFixture())->error($status);
        } else {
            ob_start();
            try {
                (new $renderer())->setException(new \Exception('Forbidden'))->setHttpCode($status)->send();
                $response = json_decode(ob_get_contents(), true, 512, JSON_THROW_ON_ERROR);
            } finally {
                ob_end_clean();
            }
        }

        $data = $renderer === JsonResponse::class ? $response : $response['data'];
        if ($status === 403) {
            $this->assertSame($authenticated, $data['authenticated']);
        } else {
            $this->assertArrayNotHasKey('authenticated', $data);
        }
        $this->assertFalse($response['success']);
    }
}

class ForbiddenRestResponseFixture
{
    use HttpJsonResponseTrait;

    public function getServiceLocator()
    {
        throw new \LogicException('The response formatter is supplied directly');
    }

    protected function getResponseFormatter(): ResponseFormatter
    {
        return new ResponseFormatter();
    }

    public function error(int $status): array
    {
        $this->response = new Response();
        $this->setErrorJsonResponse('Forbidden', 0, [], $status);
        return json_decode((string) $this->response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
