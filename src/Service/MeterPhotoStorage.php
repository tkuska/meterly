<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MeterPhoto;
use App\Entity\MeterRegister;
use App\Entity\ReadingSession;
use App\Service\Recognition\RecognitionCrop;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class MeterPhotoStorage
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function absolutePath(MeterPhoto $photo): string
    {
        $path = $photo->getStoragePath();
        // Older photos were stored under public/uploads.
        $root = str_starts_with($path, 'uploads/') ? '/public/' : '/var/';

        return $this->projectDir.$root.$path;
    }

    public function discardUpload(MeterPhoto $photo): void
    {
        $path = $this->absolutePath($photo);
        if (is_file($path)) {
            unlink($path);
        }
    }

    public function store(
        UploadedFile $uploadedFile,
        string $ownerId,
        MeterRegister $register,
        ?ReadingSession $session,
        ?RecognitionCrop $recognitionCrop = null,
    ): MeterPhoto
    {
        if (!$recognitionCrop instanceof RecognitionCrop) {
            throw new \InvalidArgumentException('Zaznacz obszar cyfr na zdjęciu.');
        }

        if (!$uploadedFile->isValid()) {
            throw new \InvalidArgumentException('Nie udało się wczytać pliku.');
        }

        $path = $uploadedFile->getPathname();
        $imageInfo = @getimagesize($path);
        if ($imageInfo === false) {
            throw new \InvalidArgumentException('Plik musi być poprawnym obrazem.');
        }

        $mimeType = $uploadedFile->getMimeType() ?? ($imageInfo['mime'] ?? null);
        if (!is_string($mimeType) || !str_starts_with($mimeType, 'image/')) {
            throw new \InvalidArgumentException('Plik musi być obrazem.');
        }

        $croppedContents = $this->cropToJpeg($path, $recognitionCrop);
        $sha256 = hash('sha256', $croppedContents);
        $directory = $this->projectDir.'/var/meter-photos';

        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('Nie udało się utworzyć katalogu na zdjęcia.');
        }

        $filename = sprintf('%s-%s.jpg', $sha256, bin2hex(random_bytes(6)));
        $targetPath = $directory.'/'.$filename;
        if (file_put_contents($targetPath, $croppedContents) === false) {
            throw new \RuntimeException('Nie udało się zapisać wycinka zdjęcia.');
        }

        return new MeterPhoto(
            $ownerId,
            $register,
            $session,
            'meter-photos/'.$filename,
            'image/jpeg',
            strlen($croppedContents),
            $sha256,
            $recognitionCrop?->left,
            $recognitionCrop?->top,
            $recognitionCrop?->width,
            $recognitionCrop?->height,
        );
    }

    private function cropToJpeg(string $path, RecognitionCrop $crop): string
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('Brak rozszerzenia GD wymaganego do przycinania zdjęć.');
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException('Nie udało się odczytać pliku obrazu.');
        }

        $source = @imagecreatefromstring($contents);
        if (!$source instanceof \GdImage) {
            throw new \InvalidArgumentException('Plik musi być poprawnym obrazem.');
        }

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        [$left, $top, $width, $height] = $this->cropPixels($crop, $sourceWidth, $sourceHeight);
        $cropped = imagecreatetruecolor($width, $height);
        if (!$cropped instanceof \GdImage) {
            throw new \RuntimeException('Nie udało się przygotować wycinka zdjęcia.');
        }

        $background = imagecolorallocate($cropped, 255, 255, 255);
        if ($background !== false) {
            imagefilledrectangle($cropped, 0, 0, $width, $height, $background);
        }

        if (!imagecopy($cropped, $source, 0, 0, $left, $top, $width, $height)) {
            throw new \RuntimeException('Nie udało się przyciąć zdjęcia.');
        }

        ob_start();
        $saved = imagejpeg($cropped, null, 88);
        $jpeg = ob_get_clean();
        if (!$saved || !is_string($jpeg) || $jpeg === '') {
            throw new \RuntimeException('Nie udało się zakodować wycinka zdjęcia.');
        }

        return $jpeg;
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private function cropPixels(RecognitionCrop $crop, int $sourceWidth, int $sourceHeight): array
    {
        $leftRatio = max(0, min(10000, $crop->left));
        $topRatio = max(0, min(10000, $crop->top));
        $widthRatio = max(1, min(10000 - $leftRatio, $crop->width));
        $heightRatio = max(1, min(10000 - $topRatio, $crop->height));

        $left = (int) floor($sourceWidth * $leftRatio / 10000);
        $top = (int) floor($sourceHeight * $topRatio / 10000);
        $right = (int) ceil($sourceWidth * ($leftRatio + $widthRatio) / 10000);
        $bottom = (int) ceil($sourceHeight * ($topRatio + $heightRatio) / 10000);

        $left = max(0, min($sourceWidth - 1, $left));
        $top = max(0, min($sourceHeight - 1, $top));
        $right = max($left + 1, min($sourceWidth, $right));
        $bottom = max($top + 1, min($sourceHeight, $bottom));

        return [$left, $top, $right - $left, $bottom - $top];
    }
}
