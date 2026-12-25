<?php

namespace App\Triage;

use App\Enums\Priority;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final readonly class TriageResult
{
    private function __construct(
        public string $category,
        public Priority $priority,
        public string $language,
        public string $summary,
        public string $suggestedReply,
        public float $confidence,
    ) {}

    /**
     * The schema sent to the model does not guarantee lengths, the range of a number or the case of a letter.
     *
     * @param  array<mixed>  $answer
     * @param  list<string>  $categories
     *
     * @throws ValidationException
     */
    public static function fromAnswer(array $answer, array $categories): self
    {
        $category = $answer['category'] ?? null;
        $answer['category'] = is_string($category)
            ? array_find($categories, fn (string $known): bool => mb_strtolower($known) === mb_strtolower($category))
            : null;
        foreach (['priority' => strtoupper(...), 'language' => strtolower(...)] as $field => $normalize) {
            $value = $answer[$field] ?? null;
            $answer[$field] = is_string($value) ? $normalize($value) : null;
        }

        /** @var array{category: string, priority: string, language: string, summary: string, suggested_reply: string, confidence: int|float|string} $valid */
        $valid = Validator::validate($answer, [
            'category' => ['required'],
            'priority' => ['required', Rule::enum(Priority::class)],
            'language' => ['required', 'regex:/^[a-z]{2}\z/'],
            'summary' => ['required', 'string', 'max:500'],
            'suggested_reply' => ['required', 'string', 'max:5000'],
            'confidence' => ['required', 'numeric', 'between:0,1'],
        ], ['category.required' => 'The category must be one of: '.implode(', ', $categories).'.']);

        return new self(
            $valid['category'],
            Priority::from($valid['priority']),
            $valid['language'],
            $valid['summary'],
            $valid['suggested_reply'],
            (float) $valid['confidence'],
        );
    }
}
