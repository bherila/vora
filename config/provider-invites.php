<?php

/*
| The identity provider's invite rules (docs/provider-invites.md). Off:
| this installation decides who may invite and keeps invite balances (invite_grants). On: the
| provider's access list for this application decides, and keeps each person's allowance;
| issuing invites gives allowances there once provider invite rules are active. Enable this
| before applying the balance migration. Reading admission history can be set independently.
*/

return [
    // Unset keeps the original behavior of following the policy switch.
    'lineage' => env('VORA_PROVIDER_INVITE_LINEAGE'),
    // Separate providers default on. Embedded sites opt in after setting up reservations.
    'group_links' => env('VORA_PROVIDER_GROUP_LINKS'),
    'rules' => (bool) env('VORA_PROVIDER_INVITE_RULES', false),

    // How long one person's answer from the provider (may they invite, how many left) is reused.
    'authority_cache_seconds' => 60,
];
