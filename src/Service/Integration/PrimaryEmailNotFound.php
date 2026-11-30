<?php

declare(strict_types=1);

namespace Buddy\Repman\Service\Integration;

/**
 * The provider has no primary e-mail address it has verified for the account, so there
 * is nothing to match a Repman account with.
 */
final class PrimaryEmailNotFound extends \RuntimeException
{
}
