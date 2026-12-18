<?php

namespace App\Services\Phone;

/** The voices Twilio can speak with, and the fixed sentences a bot needs in each language. */
final class Voices
{
    /** @var array<string, array{0: string, 1: string, 2: string, 3: string}> voice => [name, language, language name, sound] */
    public const ALL = [
        'Polly.Kajal-Neural' => ['Kajal', 'en-IN', 'English (India)', 'female'],
        'Google.en-IN-Neural2-B' => ['Arjun', 'en-IN', 'English (India)', 'male'],
        'Google.hi-IN-Neural2-A' => ['Asha', 'hi-IN', 'Hindi', 'female'],
        'Google.hi-IN-Neural2-B' => ['Rohan', 'hi-IN', 'Hindi', 'male'],
        'Polly.Joanna-Neural' => ['Joanna', 'en-US', 'English (United States)', 'female'],
        'Polly.Matthew-Neural' => ['Matthew', 'en-US', 'English (United States)', 'male'],
        'Polly.Amy-Neural' => ['Amy', 'en-GB', 'English (United Kingdom)', 'female'],
        'Polly.Brian-Neural' => ['Brian', 'en-GB', 'English (United Kingdom)', 'male'],
        'Polly.Lucia-Neural' => ['Lucia', 'es-ES', 'Spanish (Spain)', 'female'],
        'Polly.Sergio-Neural' => ['Sergio', 'es-ES', 'Spanish (Spain)', 'male'],
        'Polly.Mia-Neural' => ['Mia', 'es-MX', 'Spanish (Mexico)', 'female'],
        'Polly.Andres-Neural' => ['Andres', 'es-MX', 'Spanish (Mexico)', 'male'],
    ];

    private const PHRASES = [
        'en' => [
            'silence' => 'Sorry, I did not hear you. Could you say that again?',
            'again' => 'Sorry, something went wrong. Could you say that again?',
            'goodbye' => 'Thank you for your time. Goodbye.',
            'transfer' => 'One moment, I am connecting you with a colleague.',
            'transfer_missed' => 'Sorry, nobody is free right now. Please call again later. Goodbye.',
            'no_person' => 'Sorry, I can not connect you with a colleague on this line. Is there anything I can help you with?',
            'closed' => 'Sorry, we can not take your call right now. Please call again later. Goodbye.',
            'trouble' => 'Sorry, I can not help you right now. Please call again later. Goodbye.',
            'opted_out' => 'Of course. We will not call you again. Goodbye.',
            'invalid' => 'Sorry, that is not one of the options.',
            'no_input' => 'Sorry, I did not get that.',
        ],
        'hi' => [
            'silence' => 'माफ़ कीजिए, मुझे सुनाई नहीं दिया। क्या आप दोबारा कह सकते हैं?',
            'again' => 'माफ़ कीजिए, कुछ गड़बड़ हो गई। क्या आप दोबारा कह सकते हैं?',
            'goodbye' => 'आपके समय के लिए धन्यवाद। नमस्ते।',
            'transfer' => 'एक पल रुकिए, मैं आपको हमारे साथी से जोड़ रही हूँ।',
            'transfer_missed' => 'माफ़ कीजिए, अभी कोई उपलब्ध नहीं है। कृपया बाद में फ़ोन करें। नमस्ते।',
            'no_person' => 'माफ़ कीजिए, मैं इस लाइन पर आपको किसी साथी से नहीं जोड़ सकती। क्या मैं आपकी कोई मदद कर सकती हूँ?',
            'closed' => 'माफ़ कीजिए, हम अभी आपका फ़ोन नहीं ले सकते। कृपया बाद में फ़ोन करें। नमस्ते।',
            'trouble' => 'माफ़ कीजिए, मैं अभी आपकी मदद नहीं कर सकती। कृपया बाद में फ़ोन करें। नमस्ते।',
            'opted_out' => 'ज़रूर। हम आपको दोबारा फ़ोन नहीं करेंगे। नमस्ते।',
            'invalid' => 'माफ़ कीजिए, यह विकल्पों में से नहीं है।',
            'no_input' => 'माफ़ कीजिए, मुझे कुछ सुनाई नहीं दिया।',
        ],
        'es' => [
            'silence' => 'Perdone, no le he oído. ¿Puede repetirlo?',
            'again' => 'Perdone, algo ha fallado. ¿Puede repetirlo?',
            'goodbye' => 'Gracias por su tiempo. Adiós.',
            'transfer' => 'Un momento, le paso con un compañero.',
            'transfer_missed' => 'Lo siento, ahora no hay nadie disponible. Llame más tarde, por favor. Adiós.',
            'no_person' => 'Lo siento, en esta línea no puedo pasarle con un compañero. ¿Puedo ayudarle en algo?',
            'closed' => 'Lo siento, ahora no podemos atender su llamada. Llame más tarde, por favor. Adiós.',
            'trouble' => 'Lo siento, ahora no puedo ayudarle. Llame más tarde, por favor. Adiós.',
            'opted_out' => 'Por supuesto. No volveremos a llamarle. Adiós.',
            'invalid' => 'Perdone, esa no es una de las opciones.',
            'no_input' => 'Perdone, no le he entendido.',
        ],
    ];

    public static function language(string $voice): string
    {
        return self::ALL[$voice][1] ?? 'en-US';
    }

    public static function languageName(string $language): string
    {
        return collect(self::ALL)->firstWhere(1, $language)[2] ?? 'English';
    }

    public static function phrase(string $language, string $key): string
    {
        return (self::PHRASES[strtok($language, '-')] ?? self::PHRASES['en'])[$key];
    }

    public static function options(): array
    {
        return collect(self::ALL)->map(fn ($v, $id) => ['id' => $id, 'name' => $v[0], 'language' => $v[1], 'language_name' => $v[2], 'sound' => $v[3]])->values()->all();
    }
}
