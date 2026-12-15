<?php
declare(strict_types=1);

namespace Amwal\Payments\Plugin;

use Amwal\Payments\Model\Monitoring\Sentry;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Http;
use Throwable;

/**
 * Reports exceptions that nothing handled (the customer sees Magento's error page) when they come from
 * this module. Nothing else is touched: Magento still handles the exception as before.
 */
class ReportUncaughtException
{
    private const FRAMES_CHECKED = 5;

    public function __construct(private readonly Sentry $monitoring)
    {
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeCatchException(Http $subject, Bootstrap $bootstrap, \Exception $exception): void
    {
        if ($this->comesFromAmwal($exception)) {
            $this->monitoring->captureException($exception, [], null, 'Uncaught exception');
        }
    }

    /**
     * Thrown by this module, or close to where it was thrown (the throw site or the first few frames of
     * the trace). Looking at the whole stack would match every request, since they all pass through
     * one of our controllers.
     */
    private function comesFromAmwal(Throwable $exception): bool
    {
        if ($this->isAmwalClass($exception::class) || $this->isAmwalPath($exception->getFile())) {
            return true;
        }

        foreach (array_slice($exception->getTrace(), 0, self::FRAMES_CHECKED) as $frame) {
            if ($this->isAmwalClass((string)($frame['class'] ?? '')) || $this->isAmwalPath((string)($frame['file'] ?? ''))) {
                return true;
            }
        }

        $previous = $exception->getPrevious();

        return $previous !== null && $this->comesFromAmwal($previous);
    }

    private function isAmwalClass(string $class): bool
    {
        return str_starts_with($class, 'Amwal\\') && !str_starts_with($class, 'Amwal\\Payments\\Test\\');
    }

    /**
     * Inside this module's own directory (wherever it is installed), but not its tests.
     */
    private function isAmwalPath(string $file): bool
    {
        $module = dirname(__DIR__) . DIRECTORY_SEPARATOR;

        return str_starts_with($file, $module) && !str_starts_with($file, $module . 'Test' . DIRECTORY_SEPARATOR);
    }
}
