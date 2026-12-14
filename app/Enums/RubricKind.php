<?php

namespace App\Enums;

enum RubricKind: string
{
    case Peer = 'peer';
    case Consultant = 'consultant';
    case Direction = 'direction';
}
