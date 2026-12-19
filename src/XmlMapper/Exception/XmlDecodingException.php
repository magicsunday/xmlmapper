<?php

/**
 * This file is part of the package magicsunday/xmlmapper.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\XmlMapper\Exception;

use RuntimeException;
use Throwable;

/**
 * An XML document is invalid, ambiguous, or cannot populate the requested type.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/MIT
 * @link    https://github.com/magicsunday/xmlmapper/
 */
final class XmlDecodingException extends RuntimeException
{
    /**
     * Describe a decoding failure and, when available, the related XML location.
     *
     * @param string         $message  The reason for the failure
     * @param int            $code     The exception code
     * @param Throwable|null $previous The underlying failure
     * @param string|null    $xmlPath  The XML location, if available
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?string $xmlPath = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /** Return the XML location, or null when there is no reliable location. */
    public function getXmlPath(): ?string
    {
        return $this->xmlPath;
    }
}
