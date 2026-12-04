<?php

namespace Aixada\Bridge\Dolibarr;

use Aixada\Bridge\Dolibarr\Dolibarr;

function members_reducer(string $oper)
{
    if (!Dolibarr::enabled()) {
        return;
    }

    switch ($oper) {
        case 'createUF':
        case 'editUF':
        case 'updateMember':
        case 'delMember':
        case 'createUserMember':
        case 'removeMember':
        case 'assignUF':
    }
}

Hooks->add_action('members', '\Aixada\Bridge\Dolibarr\members_reducer', 10, 1);
