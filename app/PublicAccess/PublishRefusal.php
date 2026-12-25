<?php

namespace App\PublicAccess;

/**
 * Why a save was refused for want of the ability to publish, so the admin and
 * the API can each say it their own way.
 */
enum PublishRefusal
{
    /** The save would tick or untick the published box. */
    case Box;

    /** A new entry in a public model that has no box, where all is public at once. */
    case NewEntry;

    /** The entry is published, so any change to it is public at once. */
    case PublishedEntry;

    /** The entry is in the trash of a model without a box, so it can't come back as a draft. */
    case Restore;
}
