<?php

namespace Uhf\Monocycle\Process;

use Psr\Log\LogLevel;
use Psr\Log\LoggerInterface;
use Uhf\Monocycle\Monocycle;
use Uhf\Monocycle\Pipe\Pipe;
use Uhf\Monocycle\Stream\StreamException;
use Uhf\Monocycle\Timer\Timer;

class Process
{
    public const STDIN = 0;
    public const STDOUT = 1;
    public const STDERR = 2;

    public const SIGINT = 2;
    public const SIGKILL = 9;
    public const SIGTERM = 15;

    /** @var callable (string $data, int $pipeNum) */
    public $onData;
    /** @var callable */
    public $onStdout;
    /** @var callable */
    public $onStderr;
    /** @var callable (int $code) */
    public $onExit = null;

    private array $cmd;
    private array $descriptorSpec = [];
    private ?array $env;

    /** @var resource */
    private $process;
    private array $streams =[];

    /** @var Pipe[]  */
    private array $pipes = [];
    private int $pid;
    private ?int $exitCode = null;
    private bool $closing = false;

    private ?LoggerInterface $logger;
    private array $loggerContext;

    /**
     * @param array $cmd
     * @param array|null $descriptorSpec
     * @param LoggerInterface|null $logger
     * @param array $loggerContext
     * @param array|null $env child environment, null to inherit the current one
     */
    public function __construct(
        array $cmd,
        array $descriptorSpec = null,
        LoggerInterface $logger = null,
        array $loggerContext = [],
        ?array $env = null
    ) {
        $this->cmd = $cmd;
        $this->env = $env;

        $this->descriptorSpec = $descriptorSpec ??
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w']
            ];
        $this->logger = $logger;
        $this->loggerContext = $loggerContext;
        Monocycle::addObject($this);
    }

    public function getCmd(): array
    {
        return $this->cmd;
    }

    public function getDescriptorSpec(): array
    {
        return $this->descriptorSpec;
    }

    /**
     * @return int
     * @throws ProcessException
     */
    public function start(): int
    {
        $this->process = proc_open($this->cmd, $this->descriptorSpec, $this->streams, null, $this->env);

        if ($this->process === false) {
            throw new ProcessException('Create process error');
        }
        $this->pid = proc_get_status($this->process)['pid'];
        $this->loggerContext['pid'] = $this->pid;

        foreach ($this->descriptorSpec as $pipeNum => $desc) {
            if (!is_array($desc)) {
                throw new ProcessException('Pipe descriptor error');
            }

            [$type, $mode] = $desc;
            if ($type !== 'pipe') {
                continue;
            }
            $pipe = new Pipe(
                $this->streams[$pipeNum],
                ($mode === 'w') ? Pipe::MODE_WRITE : Pipe::MODE_READ,
                [
                    'pid' => $this->pid,
                    'pipe_num' => $pipeNum,
                ]
            );
            if (($mode === 'w')) {
                switch ($pipeNum) {
                    case self::STDOUT:
                        $pipe->onData = function (Pipe $pipe, string $data) {
                            $this->onStdout($data);
                        };
                        break;
                    case self::STDERR:
                        $pipe->onData = function (Pipe $pipe, string $data) {
                            $this->onStderr($data);
                        };
                        break;
                    default:
                        $pipe->onData = function (Pipe $pipe, string $data) use ($pipeNum) {
                            $this->onData($data, $pipeNum);
                        };
                        break;
                }
            }

            // the pipe closes after its onEnd/onError, so getPipe() still returns it inside them
            $pipe->onClose = function () use ($pipeNum) {
                unset($this->pipes[$pipeNum]);
                if (!$this->isRunning()) {
                    $this->close();
                }
            };

            $this->pipes[$pipeNum] = $pipe;
        }

        Monocycle::addProcess($this);

        if ($this->logger) {
            $this->logger->info(
                sprintf(
                    'Process started, cmd="%s", descriptorspec="%s"',
                    join(' ', $this->cmd),
                    json_encode($this->descriptorSpec)
                ),
                $this->loggerContext
            );
        }

        return $this->pid;
    }

    public function getPid(): int
    {
        return $this->pid;
    }

    /**
     * @param string $data
     * @param int $pipeNum
     * @return void
     * @throws ProcessException
     * @throws StreamException
     */
    public function write(string $data, int $pipeNum = 0)
    {
        if (empty($this->pipes[$pipeNum])) {
            throw new ProcessException("Pipe $pipeNum does not exists");
        }
        $pipe = $this->pipes[$pipeNum];
        if (empty($pipe)) {
            throw new ProcessException("Pipe $pipeNum not found");
        }

        $pipe->write($data);
    }

    /**
     * @param int $pipeNum
     * @return Pipe|null null if there is no such pipe or it is already closed
     */
    public function getPipe(int $pipeNum): ?Pipe
    {
        return $this->pipes[$pipeNum] ?? null;
    }

    /**
     * Closes the pipe once data already passed to write() has been flushed
     *
     * @param int $pipeNum
     * @param bool $graceful
     * @return void
     */
    public function closePipe(int $pipeNum, bool $graceful = true): void
    {
        $pipe = $this->getPipe($pipeNum);
        if ($pipe) {
            $pipe->close($graceful);
        }
    }

    /**
     * @return bool
     */
    public function isRunning(): bool
    {
        if (!is_resource($this->process)) {
            return false;
        }

        $status = proc_get_status($this->process);

        if (!$status['running'] && is_null($this->exitCode)) {
            // exitcode is only meaningful when the process exited on its own;
            // a signal-killed process (SIGTERM/SIGKILL/...) reports exitcode -1
            // and the real termination signal in termsig instead.
            $this->exitCode = $status['signaled'] ? (128 + $status['termsig']) : $status['exitcode'];
        }

        return $status['running'];
    }

    public function interrupt(int $timeout = null): void
    {
        $this->terminate(self::SIGINT, $timeout);
    }

    public function kill(): void
    {
        $this->terminate(self::SIGKILL);
    }

    public function terminate(int $signal = self::SIGTERM, int $timeout = null): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, $signal);
            if ($timeout !== null && $signal !== self::SIGKILL) {
                $timer = new Timer(function () {
                    if (is_resource($this->process)) {
                        proc_terminate($this->process, self::SIGKILL);
                    }
                });
                $timer->setDelay($timeout)->start();
            }
        }
    }

    /**
     * @return int
     * @throws ProcessException
     */
    public function close(): int
    {
        if ($this->closing) {
            // re-entered from a callback fired by drain() below: the outer call finishes the close
            return $this->exitCode ?? -1;
        }
        if (!is_resource($this->process)) {
            throw new ProcessException('Process handler is not resource');
        }
        $this->closing = true;
        try {
            // first, so a pipe closed from a callback below can't close the process again
            foreach ($this->pipes as $pipe) {
                $pipe->onClose = null;
            }
            // the loop reaps an exited child as soon as it sees it, maybe before its
            // last output was read: deliver it rather than drop it with the pipes
            foreach ($this->pipes as $pipe) {
                $pipe->drain();
            }
            foreach ($this->pipes as $pipe) {
                $pipe->close(false);
            }
            // the pipes' callbacks are bound to this process: keeping the closed
            // pipes would leave a reference cycle that only the cycle collector frees
            $this->pipes = [];

            $res = proc_close($this->process);
            $exitCode = $this->exitCode ?? $res;

            $this->onExit($exitCode);

            return $exitCode;
        } finally {
            // once proc_close() ran, a later close() throws again; if a callback threw
            // before it, the reaper can retry
            $this->closing = false;
        }
    }

    protected function onData(string $data, int $pipeNum = 0): void
    {
        if (is_callable($this->onData)) {
            call_user_func($this->onData, $this, $data, $pipeNum);
        }
    }

    protected function onStdout(string $data): void
    {
        if (is_callable($this->onStdout)) {
            call_user_func($this->onStdout, $this, $data);
        }
    }

    protected function onStderr(string $data): void
    {
        if (is_callable($this->onStderr)) {
            call_user_func($this->onStderr, $this, $data);
        }
    }

    protected function onExit(int $code): void
    {
        Monocycle::deleteProcess($this->pid);
        if (is_callable($this->onExit)) {
            call_user_func($this->onExit, $this, $code);
        }
        if ($this->logger) {
            $this->logger->log(
                (!$code) ? LogLevel::INFO : LogLevel::WARNING,
                'Process exited with code ' . $code,
                $this->loggerContext
            );
        }
    }
}
