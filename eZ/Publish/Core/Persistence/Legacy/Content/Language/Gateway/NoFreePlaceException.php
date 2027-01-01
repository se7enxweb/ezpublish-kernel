<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway;

use RuntimeException;

/**
 * No bit of the language masks is left for another language.
 *
 * @internal
 */
final class NoFreePlaceException extends RuntimeException {}
