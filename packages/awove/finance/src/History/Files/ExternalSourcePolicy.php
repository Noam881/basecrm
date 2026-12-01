<?php

namespace Awove\Finance\History\Files;

/**
 * Explicit server-owned Finance purpose and exact facts-field authorization, before raw URL resolution.
 * Pin source account/board/item, actual parent receipts, column, scalar ordinal, remote provider and
 * the supplied provider document ID (or require null). Neither a hostname nor Finance custody proves purpose.
 */
interface ExternalSourcePolicy extends SourcePolicy {}
