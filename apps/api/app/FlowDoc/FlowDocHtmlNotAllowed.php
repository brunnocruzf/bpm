<?php

namespace App\FlowDoc;

use InvalidArgumentException;

/** Texto com marcação HTML: a resposta vira "Texto não aceito" (código `html_not_allowed`) sem depender da frase da mensagem. */
final class FlowDocHtmlNotAllowed extends InvalidArgumentException {}
