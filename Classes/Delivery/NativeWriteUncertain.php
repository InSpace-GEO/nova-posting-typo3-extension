<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

/** The write may have committed. Reconcile via the operation marker; never report or rewrite blindly. */
final class NativeWriteUncertain extends \RuntimeException {}
