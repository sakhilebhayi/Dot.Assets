<?php

declare(strict_types=1);

namespace App\Enums;

enum DisposalMethod: string
{
    case Sale = 'sale';
    case Auction = 'auction';
    case TradeIn = 'trade_in';
    case Donation = 'donation';
    case TransferOut = 'transfer_out';
    case Scrap = 'scrap';
    case Loss = 'loss';
    case WriteOff = 'write_off';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::TradeIn => 'Trade-in',
            self::TransferOut => 'Transfer out of the organisation',
            self::Loss => 'Loss or theft',
            self::WriteOff => 'Write-off',
            default => ucfirst($this->value),
        };
    }

    /** Methods that bring money in: the proceeds are asked for. */
    public function bringsProceeds(): bool
    {
        return in_array($this, [self::Sale, self::Auction, self::TradeIn], true);
    }
}
