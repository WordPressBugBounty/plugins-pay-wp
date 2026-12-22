<?php

namespace WPDesk\GatewayWPPay\BlueMediaApi\Exception;

/** Only fixed, non-sensitive reason codes may be used as messages. */
final class RPANRejected extends \RuntimeException {}
