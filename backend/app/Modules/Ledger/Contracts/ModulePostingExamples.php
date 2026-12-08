<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * A module's worked posting examples as the Ledger's one sign-off sheet (design 10.5; PostingExampleSheets): Fees'
 * P1 to P10, Payables' P11 to P14, Banking's P15 to P17. The module gives its text prefix (`<module>.posting_examples`,
 * which holds `title`, `intro`, `sign_off_text` and, per example, `<key>.title`, `.explanation` and `.description`),
 * why its sheet cannot be made yet, and its examples; this class lays them out. Never stored.
 */
abstract readonly class ModulePostingExamples
{
    public function __construct(private PostingExampleSheets $sheets) {}

    /** The module's translation prefix, such as `payables.posting_examples`. */
    abstract protected function texts(): string;

    /** Why the school's examples cannot be shown yet, as a translation key, or null. */
    abstract public function refusal(): ?string;

    /**
     * The examples in the order printed. Called only when refusal() is null.
     *
     * @return list<PostingExample>
     */
    abstract protected function examples(): array;

    /** How a party line names its party ("the supplier"); none by default. */
    protected function party(): string
    {
        return '';
    }

    public function render(string $printedBy): string
    {
        return $this->sheets->render(...$this->sheet($printedBy));
    }

    /** @return array{title: string, intro: string, signOff: string, printedBy: string, examples: list<array{code: string, title: string, explanation: string, on: string, description: string, source: string, opening: bool, lines: list<array{account: string, party: string, debit: string, credit: string}>}>} */
    public function contents(string $printedBy): array
    {
        return $this->sheets->contents(...$this->sheet($printedBy));
    }

    /** One example: its code as printed, and its title and explanation from the texts under $key. */
    protected function example(string $code, string $key, PostingRequest $request): PostingExample
    {
        return new PostingExample($code, $this->text("{$key}.title"), $this->text("{$key}.explanation"), $request, $this->party());
    }

    /** The narration of the example under $key. */
    protected function description(string $key): string
    {
        return $this->text("{$key}.description");
    }

    /** @return array{string, string, string, list<PostingExample>, string} the sheet's title, intro, sign-off, examples and printer */
    private function sheet(string $printedBy): array
    {
        return [$this->text('title'), $this->text('intro'), $this->text('sign_off_text'), $this->examples(), $printedBy];
    }

    private function text(string $key): string
    {
        return (string) __("{$this->texts()}.{$key}");
    }
}
