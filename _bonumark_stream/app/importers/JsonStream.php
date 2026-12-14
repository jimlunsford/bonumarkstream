<?php

/** A JSON document a BMS_JsonStream read is not valid JSON. */
class BMS_JsonStreamError extends RuntimeException
{
}

/**
 * Reads one JSON document from a stream a piece at a time, so a file of any
 * size is read with the same memory.
 *
 * It walks the containers the caller enters, checking their commas, colons,
 * and brackets, and hands back each value inside them as its JSON text, for
 * the caller to decode with json_decode(), which checks it as strictly as it
 * checks a whole document. Only the value being read is held in memory.
 * Anything that is not valid JSON throws BMS_JsonStreamError.
 */
final class BMS_JsonStream
{
    private const WHITESPACE = " \t\n\r";

    /** @var resource */
    private $handle;
    private int $chunkBytes;
    private string $buffer = '';
    /** Where reading continues in $buffer. */
    private int $position = 0;
    /** The start in $buffer of a value being kept, or -1. */
    private int $hold = -1;
    private bool $ended = false;
    /** @var list<array{close:string,count:int}> the containers entered and not yet left */
    private array $open = [];

    /** @param resource $handle read from where it is, $chunkBytes at a time */
    public function __construct($handle, int $chunkBytes = 1048576)
    {
        $this->handle = $handle;
        $this->chunkBytes = max(1, $chunkBytes);
    }

    /** The next character that is not whitespace, without reading it; '' at the end. */
    public function peek(): string
    {
        while (true) {
            $this->position += strspn($this->buffer, self::WHITESPACE, $this->position);
            if ($this->position < strlen($this->buffer)) {
                return $this->buffer[$this->position];
            }
            if (!$this->fill()) {
                return '';
            }
        }
    }

    /**
     * Before the document: read past a prefix that ends with the first
     * $marker, such as the "window.YTD.tweets.part0 =" a Twitter/X archive
     * puts before its JSON. A document that starts with an object or array
     * has none.
     */
    public function skipPrefix(string $marker): void
    {
        $first = $this->peek();
        if ($first === '{' || $first === '[' || $marker === '') {
            return;
        }
        while (($found = strpos($this->buffer, $marker, $this->position)) === false) {
            // Only the end of what has been searched could start the marker.
            $this->position = max($this->position, strlen($this->buffer) - strlen($marker) + 1);
            if (!$this->fill()) {
                throw new BMS_JsonStreamError('No JSON value follows the prefix.');
            }
        }
        $this->position = $found + strlen($marker);
    }

    /** Enter the object or array that comes next; returns '{' or '['. */
    public function enter(): string
    {
        $char = $this->peek();
        if ($char !== '{' && $char !== '[') {
            throw new BMS_JsonStreamError('An object or array was expected.');
        }
        $this->position++;
        $this->open[] = ['close' => $char === '{' ? '}' : ']', 'count' => 0];
        return $char;
    }

    /** In an entered array: true when another element follows; false once the array is left. */
    public function nextElement(): bool
    {
        return $this->next(']');
    }

    /** In an entered object: the key of the next member, before its value; null once the object is left. */
    public function nextKey(): ?string
    {
        if (!$this->next('}')) {
            return null;
        }
        if ($this->peek() !== '"') {
            throw new BMS_JsonStreamError('An object key must be a string.');
        }
        $key = json_decode($this->value(true));
        if (!is_string($key)) {
            throw new BMS_JsonStreamError('An object key is not valid JSON.');
        }
        if ($this->peek() !== ':') {
            throw new BMS_JsonStreamError('A colon must follow an object key.');
        }
        $this->position++;
        return $key;
    }

    /** The next value as its JSON text. */
    public function raw(): string
    {
        return $this->value(true);
    }

    /** The next value, decoded. */
    public function decode(): mixed
    {
        $raw = $this->value(true);
        $value = json_decode($raw, true);
        if ($value === null && json_last_error() !== JSON_ERROR_NONE) {
            throw new BMS_JsonStreamError('A value is not valid JSON.');
        }
        return $value;
    }

    /** Read past the next value without keeping it. Only its brackets and strings are checked. */
    public function skip(): void
    {
        $this->value(false);
    }

    /**
     * Read past the next value, checking it: each value directly inside an
     * object or array is decoded on its own, so only one is held at a time.
     * Returns how many values the object or array holds, or 0 for any other
     * value.
     */
    public function check(): int
    {
        $first = $this->peek();
        if ($first !== '{' && $first !== '[') {
            $this->decode();
            return 0;
        }
        $count = 0;
        if ($this->enter() === '{') {
            while ($this->nextKey() !== null) {
                $this->decode();
                $count++;
            }
            return $count;
        }
        while ($this->nextElement()) {
            $this->decode();
            $count++;
        }
        return $count;
    }

    /** After the document: only whitespace, or the characters in $trailing, may follow. */
    public function finish(string $trailing = ''): void
    {
        if ($this->open !== []) {
            throw new BMS_JsonStreamError('The JSON ends before its last object or array is closed.');
        }
        while (true) {
            $this->position += strspn($this->buffer, self::WHITESPACE . $trailing, $this->position);
            if ($this->position < strlen($this->buffer)) {
                throw new BMS_JsonStreamError('Something follows the JSON document.');
            }
            if (!$this->fill()) {
                return;
            }
        }
    }

    private function next(string $close): bool
    {
        $depth = count($this->open) - 1;
        if ($depth < 0 || $this->open[$depth]['close'] !== $close) {
            throw new LogicException('BMS_JsonStream is not in that kind of container.');
        }
        $char = $this->peek();
        if ($char === $close) {
            $this->position++;
            array_pop($this->open);
            return false;
        }
        if ($this->open[$depth]['count'] > 0) {
            if ($char !== ',') {
                throw new BMS_JsonStreamError('A comma or a closing bracket was expected.');
            }
            $this->position++;
            $char = $this->peek();
            if ($char === $close) {
                throw new BMS_JsonStreamError('A value was expected after a comma.');
            }
        }
        if ($char === '') {
            throw new BMS_JsonStreamError('The JSON ends before its last object or array is closed.');
        }
        $this->open[$depth]['count']++;
        return true;
    }

    /** Read the next value: its JSON text when $keep, otherwise ''. */
    private function value(bool $keep): string
    {
        $first = $this->peek();
        if ($first === '') {
            throw new BMS_JsonStreamError('The JSON ends where a value was expected.');
        }
        if ($first === '}' || $first === ']' || $first === ',' || $first === ':') {
            throw new BMS_JsonStreamError('A value was expected.');
        }
        $this->hold = $keep ? $this->position : -1;
        try {
            if ($first === '"') {
                $this->position++;
                $this->skipString();
            } elseif ($first === '{' || $first === '[') {
                $depth = 0;
                while (true) {
                    $this->position += strcspn($this->buffer, '"{}[]', $this->position);
                    if ($this->position >= strlen($this->buffer)) {
                        if (!$this->fill()) {
                            throw new BMS_JsonStreamError('The JSON ends inside an object or array.');
                        }
                        continue;
                    }
                    $char = $this->buffer[$this->position++];
                    if ($char === '"') {
                        $this->skipString();
                    } elseif ($char === '{' || $char === '[') {
                        $depth++;
                    } elseif (--$depth === 0) {
                        break;
                    }
                }
            } else {
                // A number or true, false, or null: up to the next delimiter.
                while (true) {
                    $this->position += strcspn($this->buffer, ',}]:' . self::WHITESPACE, $this->position);
                    if ($this->position < strlen($this->buffer) || !$this->fill()) {
                        break;
                    }
                }
            }
            return $keep ? substr($this->buffer, $this->hold, $this->position - $this->hold) : '';
        } finally {
            $this->hold = -1;
        }
    }

    /**
     * Move past the rest of a string whose opening quote has been read.
     * Backslashes are counted up from the place they end: PHP's JIT
     * miscompiled loops that count down (docs/COMPATIBILITY.md).
     */
    private function skipString(): void
    {
        while (true) {
            $quote = strpos($this->buffer, '"', $this->position);
            if ($quote === false) {
                // Keep the backslashes at the end: they may escape what comes next.
                $end = strlen($this->buffer);
                $trailing = 0;
                while ($trailing < $end - $this->position && $this->buffer[$end - 1 - $trailing] === '\\') {
                    $trailing++;
                }
                $this->position = $end - $trailing;
                if (!$this->fill()) {
                    throw new BMS_JsonStreamError('The JSON ends inside a string.');
                }
                continue;
            }
            $slashes = 0;
            while ($slashes < $quote && $this->buffer[$quote - 1 - $slashes] === '\\') {
                $slashes++;
            }
            $this->position = $quote + 1;
            if ($slashes % 2 === 0) {
                return;
            }
        }
    }

    /** Read more of the stream, letting go of what has been read; false at the end. */
    private function fill(): bool
    {
        if ($this->ended) {
            return false;
        }
        $drop = $this->hold >= 0 ? min($this->hold, $this->position) : $this->position;
        if ($drop > 0) {
            $this->buffer = substr($this->buffer, $drop);
            $this->position -= $drop;
            if ($this->hold >= 0) {
                $this->hold -= $drop;
            }
        }
        $chunk = fread($this->handle, $this->chunkBytes);
        if ($chunk === false || $chunk === '') {
            $this->ended = true;
            return false;
        }
        $this->buffer .= $chunk;
        return true;
    }
}
