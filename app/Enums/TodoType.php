<?php

namespace App\Enums;

enum TodoType: string
{
    case HANDOVER = 'handover';
    case REPAIR = 'repair';
    case HANDOVER_OVERDUE = 'handover_overdue';
    case CARD_RETURN = 'card_return';
    case CONSULT_TRANSFER = 'consult_transfer';
    case VISITOR = 'visitor';

    public function label(): string
    {
        return match ($this) {
            self::HANDOVER => '交接',
            self::REPAIR => '维修',
            self::HANDOVER_OVERDUE => '交接超时提醒',
            self::CARD_RETURN => '房卡归还',
            self::CONSULT_TRANSFER => '咨询移交',
            self::VISITOR => '人员来访',
        };
    }
}
