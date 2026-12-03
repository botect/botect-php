<?php

declare(strict_types=1);

namespace Botect;

enum Operation: string
{
    case RefreshAddressLists = 'refresh_address_lists';
    case RefreshFarmSignatures = 'refresh_farm_signatures';
    case RefreshVerdict = 'refresh_verdict';
    case AssertLoggedIn = 'assert_logged_in';
    case RecordPage = 'record_page';
    case ForwardEvents = 'forward_events';
}
