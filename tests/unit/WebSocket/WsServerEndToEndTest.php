<?php
namespace Ratchet\WebSocket;

use PHPUnit\Framework\TestCase;
use Ratchet\ConnectionInterface;
use Ratchet\Http\HttpServer;
use Ratchet\MessageComponentInterface;
use Ratchet\Server\EchoServer;
use Ratchet\Server\IoServer;
use React\EventLoop\Factory;
use React\EventLoop\LoopInterface;
use React\Socket\ConnectionInterface as SocketConnection;
use React\Socket\Connector;
use React\Socket\Server;

/**
 * Real server on a local socket: HTTP upgrade, framing, keepalive and close, with every
 * PHP notice/deprecation raised during the run turned into a test failure.
 *
 * @covers Ratchet\WebSocket\WsServer
 * @covers Ratchet\WebSocket\WsConnection
 * @covers Ratchet\Server\IoServer
 * @covers Ratchet\Http\HttpServer
 */
class WsServerEndToEndTest extends TestCase {
    /** @var LoopInterface */
    private $loop;

    /** @var Server */
    private $socket;

    /** @var string[] */
    private $errors = [];

    /**
     * @before
     */
    public function setUpServer() {
        $this->errors = [];
        set_error_handler(function ($errno, $errstr, $errfile, $errline) {
            // errors silenced with @ are not escalated by applications either
            if (error_reporting() & $errno) {
                $this->errors[] = "[$errno] $errstr in $errfile:$errline";
            }
            return true;
        });
        $this->loop = Factory::create();
        $this->socket = new Server('127.0.0.1:0', $this->loop);
    }

    /**
     * @after
     */
    public function tearDownServer() {
        $this->socket->close();
        restore_error_handler();
        $this->assertSame([], $this->errors, 'PHP errors raised while serving');
    }

    public function testHandshakeEchoAndClose() {
        $ws = new WsServer(new EchoServer);
        new IoServer(new HttpServer($ws), $this->socket, $this->loop);

        $received = $this->runClient(function (SocketConnection $conn, &$state) {
            if ($state['step'] === 'open') {
                $state['step'] = 'echo';
                $conn->write(self::frame(0x1, 'Hello 8.4'));
            } elseif ($state['step'] === 'echo' && $frame = self::parseFrame($state['buffer'])) {
                $state['frames'][] = $frame;
                $state['step'] = 'close';
                $conn->write(self::frame(0x8, pack('n', 1000)));
            } elseif ($state['step'] === 'close' && $frame = self::parseFrame($state['buffer'])) {
                $state['frames'][] = $frame;
                $state['step'] = 'done';
            }
        });

        $this->assertSame('done', $received['step']);
        $this->assertSame([0x1, 'Hello 8.4'], $received['frames'][0]);
        $this->assertSame(0x8, $received['frames'][1][0]);
        $this->assertSame(1000, unpack('n', $received['frames'][1][1])[1]);
    }

    public function testConnectionsAreTrackedAndReleased() {
        $app = new TrackingComponent;
        $ws = new WsServer($app);
        new IoServer(new HttpServer($ws), $this->socket, $this->loop);

        $received = $this->runClient(function (SocketConnection $conn, &$state) {
            if ($state['step'] === 'open') {
                $state['step'] = 'done';
                $conn->close();
            }
        });

        $this->assertSame('done', $received['step']);
        $this->assertSame(1, $app->opened);
        $this->assertSame(1, $app->closed);
    }

    public function testKeepAlivePing() {
        $ws = new WsServer(new EchoServer);
        $ws->enableKeepAlive($this->loop, 0.1);
        new IoServer(new HttpServer($ws), $this->socket, $this->loop);

        $received = $this->runClient(function (SocketConnection $conn, &$state) {
            if ($state['step'] === 'open') {
                $state['step'] = 'ping';
            } elseif ($state['step'] === 'ping' && $frame = self::parseFrame($state['buffer'])) {
                $state['frames'][] = $frame;
                $conn->write(self::frame(0xA, $frame[1]));
                $state['step'] = 'done';
            }
        });

        $this->assertSame('done', $received['step']);
        $this->assertSame(0x9, $received['frames'][0][0]);
    }

    /**
     * Connects a raw TCP client, performs the upgrade and hands every read to $onData
     * until it sets the step to "done" (or the timeout expires).
     */
    private function runClient(callable $onData) {
        $state = ['step' => 'handshake', 'buffer' => '', 'frames' => []];
        $loop = $this->loop;
        $key = base64_encode(random_bytes(16));

        $timeout = $loop->addTimer(3, function () use ($loop) {
            $loop->stop();
        });

        (new Connector($loop))->connect($this->socket->getAddress())->then(function (SocketConnection $conn) use (&$state, $onData, $loop, $key, $timeout) {
            $conn->on('data', function ($data) use ($conn, &$state, $onData, $loop, $key, $timeout) {
                $state['buffer'] .= $data;
                if ($state['step'] === 'handshake') {
                    $pos = strpos($state['buffer'], "\r\n\r\n");
                    if ($pos === false) {
                        return;
                    }
                    $headers = substr($state['buffer'], 0, $pos);
                    $state['buffer'] = (string)substr($state['buffer'], $pos + 4);
                    $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
                    $state['step'] = (strpos($headers, 'HTTP/1.1 101') === 0 && stripos($headers, "Sec-WebSocket-Accept: $accept") !== false) ? 'open' : 'bad handshake';
                }
                do {
                    $before = [$state['step'], strlen($state['buffer'])];
                    $onData($conn, $state);
                } while ($state['step'] !== 'done' && $before !== [$state['step'], strlen($state['buffer'])]);
                if ($state['step'] === 'done') {
                    $loop->cancelTimer($timeout);
                    $loop->futureTick(function () use ($conn, $loop) {
                        $conn->close();
                        $loop->futureTick([$loop, 'stop']);
                    });
                }
            });
            $conn->on('close', function () use (&$state, $loop, $timeout) {
                if ($state['step'] === 'done') {
                    $loop->cancelTimer($timeout);
                    $loop->futureTick([$loop, 'stop']);
                }
            });
            $conn->write("GET /chat HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                . "Sec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n\r\n");
        }, function (\Exception $e) use ($loop) {
            $loop->stop();
            throw $e;
        });

        $loop->run();

        return $state;
    }

    /** Masked client frame */
    private static function frame($opcode, $payload) {
        $len = strlen($payload);
        $mask = random_bytes(4);
        $head = chr(0x80 | $opcode) . ($len < 126 ? chr(0x80 | $len) : chr(0x80 | 126) . pack('n', $len));
        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }

        return $head . $mask . $masked;
    }

    /** Unmasked server frame from the start of $buffer, or null if it is incomplete */
    private static function parseFrame(&$buffer) {
        if (strlen($buffer) < 2) {
            return null;
        }
        $len = ord($buffer[1]) & 0x7F;
        $offset = 2;
        if ($len === 126) {
            if (strlen($buffer) < 4) {
                return null;
            }
            $len = unpack('n', substr($buffer, 2, 2))[1];
            $offset = 4;
        }
        if (strlen($buffer) < $offset + $len) {
            return null;
        }
        $frame = [ord($buffer[0]) & 0x0F, (string)substr($buffer, $offset, $len)];
        $buffer = (string)substr($buffer, $offset + $len);

        return $frame;
    }
}

class TrackingComponent implements MessageComponentInterface {
    public $opened = 0;
    public $closed = 0;

    public function onOpen(ConnectionInterface $conn) {
        $this->opened++;
    }

    public function onMessage(ConnectionInterface $from, $msg) {
    }

    public function onClose(ConnectionInterface $conn) {
        $this->closed++;
    }

    public function onError(ConnectionInterface $conn, \Exception $e) {
    }
}
