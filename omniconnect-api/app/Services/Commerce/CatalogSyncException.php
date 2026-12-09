<?php

namespace App\Services\Commerce;

/** A Meta catalog sync that cannot start (no catalog / channel connected). */
class CatalogSyncException extends \RuntimeException {}
