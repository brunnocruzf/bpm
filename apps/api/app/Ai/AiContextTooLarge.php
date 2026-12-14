<?php

namespace App\Ai;

use RuntimeException;

/** O contexto não cabe no orçamento nem depois de compactado ao máximo (B13). */
final class AiContextTooLarge extends RuntimeException {}
