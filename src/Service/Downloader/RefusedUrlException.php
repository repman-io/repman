<?php

declare(strict_types=1);

namespace Buddy\Repman\Service\Downloader;

/**
 * The URL, or one it redirects to, is not going to be requested at all. Asking again
 * gives the same answer, so this is not retried.
 */
final class RefusedUrlException extends \RuntimeException
{
}
