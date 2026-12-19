<?php

/*
| The identity provider's invite rules (docs/provider-invites.md). Off:
| this installation decides who may invite and keeps invite balances (invite_grants). On: the
| provider's access list for this application decides, and keeps each person's allowance;
| issuing invites gives allowances there, and the invite tree also follows the provider's
| admissions. Turn it on once the provider's access list for this application is active and
| vora:move-invite-balances-to-provider has moved the balances.
*/

return [
    // Unset keeps the original behavior of following the policy switch.
    'lineage' => env('VORA_PROVIDER_INVITE_LINEAGE'),
    'rules' => (bool) env('VORA_PROVIDER_INVITE_RULES', false),

    // How long one person's answer from the provider (may they invite, how many left) is reused.
    'authority_cache_seconds' => 60,
];
