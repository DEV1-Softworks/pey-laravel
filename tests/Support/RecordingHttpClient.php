<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests\Support;

use GuzzleHttp\Exception\ConnectException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A PSR-18 client that records each request and then fails as if the network
 * were down, so nothing ever leaves the test process.
 */
final class RecordingHttpClient implements ClientInterface
{
    /**
     * @var list<RequestInterface>
     */
    public array $requests = [];

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        throw new ConnectException('The test network is down.', $request);
    }
}
