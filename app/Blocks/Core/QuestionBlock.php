<?php

namespace App\Blocks\Core;

use App\Blocks\BlockField;
use App\Blocks\BlockType;

final class QuestionBlock extends BlockType
{
    public function key(): string
    {
        return 'question';
    }

    public function label(): string
    {
        return 'Question';
    }

    public function description(): string
    {
        return 'A question that opens to show its answer.';
    }

    public function icon(): string
    {
        return 'circle-question-mark';
    }

    public function fields(): array
    {
        return [
            new BlockField('question', 'Question', 'text', required: true),
            new BlockField('answer', 'Answer', 'rich_text', required: true),
        ];
    }
}
