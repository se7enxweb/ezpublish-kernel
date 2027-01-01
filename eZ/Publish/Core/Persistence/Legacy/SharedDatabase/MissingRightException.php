<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\SharedDatabase;

use RuntimeException;

/**
 * The database user is not allowed to read the table with the data of the website.
 *
 * @internal
 */
final class MissingRightException extends RuntimeException {}
