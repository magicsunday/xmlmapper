<?php

/**
 * This file is part of the package magicsunday/xmlmapper.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Test\Fixture;

use MagicSunday\XmlMapper\Annotation\XmlAttribute;
use MagicSunday\XmlSerializable;

/**
 * Fixture with required constructor parameters and readonly fields.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/MIT
 * @link    https://github.com/magicsunday/xmlmapper/
 */
final readonly class RequiredReading implements XmlSerializable
{
    /**
     * @param string $id    The reading identifier
     * @param float  $value The measured value
     */
    public function __construct(
        #[XmlAttribute]
        public string $id,
        public float $value,
    ) {
    }
}
