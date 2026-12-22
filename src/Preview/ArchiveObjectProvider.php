<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Preview;

use Sulu\Content\Infrastructure\Sulu\Preview\ContentObjectProvider;

/**
 * Preview provider for archives.
 *
 * Uses the Sulu core provider, so the live preview maps every form field of
 * the unsaved form (and a template change) onto the draft content, exactly
 * like for articles. The class is kept so existing service references stay valid.
 */
class ArchiveObjectProvider extends ContentObjectProvider
{
}
