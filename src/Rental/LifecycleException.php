<?php
/**
 * Lifecycle error.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * A rental cannot move to the asked status. The message is shown to the merchant.
 */
final class LifecycleException extends \RuntimeException {
}
