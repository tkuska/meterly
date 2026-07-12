<?php

declare(strict_types=1);

namespace App\Service\Recognition;

use App\Service\DecimalArithmetic;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class PythonMeterReadingRecognizer implements MeterReadingRecognizerInterface
{
    public function __construct(
        #[Autowire('%env(resolve:RECOGNITION_SERVICE_URL)%')]
        private readonly string $serviceUrl,
        private readonly DecimalArithmetic $decimalArithmetic,
        private readonly ?HttpClientInterface $httpClient = null,
    ) {
    }

    public function recognize(string $imagePath, string $mimeType, ?RecognitionCrop $crop = null): RecognitionResult
    {
        $client = $this->httpClient ?? HttpClient::create([
            'timeout' => 30,
        ]);

        $fields = [
            'image' => DataPart::fromPath($imagePath, basename($imagePath), $mimeType),
        ];

        if ($crop instanceof RecognitionCrop) {
            $fields['crop_left'] = (string) $crop->left;
            $fields['crop_top'] = (string) $crop->top;
            $fields['crop_width'] = (string) $crop->width;
            $fields['crop_height'] = (string) $crop->height;
        }

        $formData = new FormDataPart($fields);

        $response = $client->request('POST', rtrim($this->serviceUrl, '/').'/v1/recognize', [
            'headers' => array_merge(
                ['Accept' => 'application/json'],
                $formData->getPreparedHeaders()->toArray(),
            ),
            'body' => $formData->bodyToIterable(),
        ]);

        $statusCode = $response->getStatusCode();
        $payload = $response->toArray(false);

        if ($statusCode >= 400) {
            $message = is_string($payload['detail'] ?? null) ? $payload['detail'] : 'Recognition service returned an error.';
            throw new RecognitionServiceException($message, $statusCode);
        }

        $candidates = [];

        foreach (($payload['candidates'] ?? []) as $index => $candidatePayload) {
            if (!is_array($candidatePayload)) {
                continue;
            }

            $rawValue = (string) ($candidatePayload['raw_value'] ?? '');
            $normalizedValue = (string) ($candidatePayload['normalized_value'] ?? '');

            if ($rawValue === '' || $normalizedValue === '') {
                continue;
            }

            try {
                $normalizedValue = $this->decimalArithmetic->normalize($normalizedValue, 6);
            } catch (\InvalidArgumentException) {
                continue;
            }

            $confidence = null;
            if (array_key_exists('confidence', $candidatePayload) && $candidatePayload['confidence'] !== null) {
                $confidence = $this->decimalArithmetic->normalize((string) $candidatePayload['confidence'], 4);
            }

            $candidates[] = new RecognitionCandidateData($rawValue, $normalizedValue, $confidence);
        }

        $warnings = [];
        foreach (($payload['warnings'] ?? []) as $warning) {
            if (is_string($warning) && $warning !== '') {
                $warnings[] = $warning;
            }
        }

        return new RecognitionResult(
            'python-recognition-service',
            is_string($payload['model'] ?? null) ? $payload['model'] : null,
            is_string($payload['model_version'] ?? null) ? $payload['model_version'] : null,
            $candidates,
            $warnings,
            is_array($payload) ? $payload : null,
        );
    }
}
