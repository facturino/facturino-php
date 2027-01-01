<?php

declare(strict_types=1);

namespace Facturino\Model;

/** Transmission axis of an invoice; a collection never moves it. */
enum TransmissionStatus: string
{
    case NotApplicable = 'not_applicable';
    case Pending = 'pending';
    case Sending = 'sending';
    case Deposited = 'deposited';
    case Transmitted = 'transmitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
