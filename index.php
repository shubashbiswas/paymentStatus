<?php

/**
 * @file plugins/generic/paymentStatus/index.php
 *
 * Copyright (c) 2026
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @ingroup plugins_generic_paymentStatus
 * @brief Wrapper for Payment Status generic plugin.
 *
 */

require_once(__DIR__ . '/PaymentStatusPlugin.php');

return new \PaymentStatusPlugin();
