<?php
/**
 * A requested period that is too long to work with.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by PeriodFactory::from_input() when a period is longer than the limit it was given, so
 * an absurd end date is refused before it is checked or priced.
 *
 * @since 1.1.0
 */
final class PeriodTooLongException extends \InvalidArgumentException {
}
