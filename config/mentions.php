<?php

/*
 * @mention links (MentionLaneEditService).
 *
 * A mention's email/bell link lends the mentioned employee their own
 * department's Notes and Files on the project for this many days. Read when a
 * mention is made and stored on it (notes_mentions.edit_expires_at), so a
 * change applies to new mentions; existing ones are changed with
 * `php artisan mentions:expiry`. Values below 1 fall back to 1.
 */
return [
    'edit_days' => (int) env('MENTION_EDIT_DAYS', 7),
];
