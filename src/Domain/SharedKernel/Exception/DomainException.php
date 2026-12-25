<?php

declare(strict_types=1);

namespace App\Domain\SharedKernel\Exception;

use Exception;
use Throwable;

/**
 * Base des exceptions métier. Le message reste en anglais ; il sert aussi de clé de traduction
 * (domaine `exceptions`), traduit à la frontière dans la langue de la requête.
 *
 * Un message qui porte des valeurs les nomme dans son gabarit (`%min%`) et les passe à part
 * (`parameters: ['%min%' => $min]`) : le message anglais les remplace, la traduction aussi, et le
 * gabarit reste une clé fixe.
 */
class DomainException extends Exception
{
    private readonly string $template;

    /** @var array<string, string> */
    private readonly array $parameters;

    /**
     * @param array<string, int|string> $parameters
     */
    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null, array $parameters = [])
    {
        $this->template = $message;
        $this->parameters = array_map(strval(...), $parameters);

        parent::__construct(strtr($message, $this->parameters), $code, $previous);
    }

    /**
     * Le message avant remplacement des valeurs : la clé de sa traduction.
     */
    public function getMessageTemplate(): string
    {
        return $this->template;
    }

    /**
     * @return array<string, string>
     */
    public function getMessageParameters(): array
    {
        return $this->parameters;
    }
}
