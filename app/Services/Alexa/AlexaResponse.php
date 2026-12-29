<?php

namespace App\Services\Alexa;

class AlexaResponse
{
    /**
     * @param  array<string, mixed>|null  $card
     * @return array<string, mixed>
     */
    public static function make(
        string $text,
        bool $shouldEndSession = false,
        ?string $reprompt = null,
        ?array $card = null,
    ): array {
        $response = [
            'outputSpeech' => self::ssml($text),
            'shouldEndSession' => $shouldEndSession,
        ];

        if ($card !== null) {
            $response['card'] = $card;
        }

        if ($reprompt !== null) {
            $response['reprompt'] = [
                'outputSpeech' => self::ssml($reprompt),
            ];
        }

        return [
            'version' => '1.0',
            'response' => $response,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function linkAccountCard(): array
    {
        return ['type' => 'LinkAccount'];
    }

    /**
     * @return array<string, string>
     */
    public static function simpleCard(string $title, string $content): array
    {
        return [
            'type' => 'Simple',
            'title' => $title,
            'content' => $content,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function linkAccount(): array
    {
        return self::make(
            text: Speech::linkAccount(),
            shouldEndSession: true,
            card: self::linkAccountCard(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function welcome(): array
    {
        return self::make(
            text: Speech::welcome(),
            shouldEndSession: false,
            reprompt: Speech::welcomeReprompt(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function help(): array
    {
        return self::make(Speech::help(), shouldEndSession: false);
    }

    /**
     * @return array<string, mixed>
     */
    public static function stop(): array
    {
        return self::make(Speech::stop(), shouldEndSession: true);
    }

    /**
     * @return array<string, mixed>
     */
    public static function fallback(): array
    {
        return self::make(
            text: Speech::fallback(),
            shouldEndSession: false,
            reprompt: Speech::help(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function sessionEnded(): array
    {
        return [
            'version' => '1.0',
            'response' => [
                'shouldEndSession' => true,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function ssml(string $text): array
    {
        return [
            'type' => 'SSML',
            'ssml' => '<speak>'.htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8').'</speak>',
        ];
    }
}
