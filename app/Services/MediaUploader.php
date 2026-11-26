<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Laravel\Facades\Image;

class MediaUploader
{
    protected string $disk = 'public';
    
    /**
     * Upload a file (generic method, alias for uploadImage)
     */
    public function upload(
        UploadedFile $file,
        string $folder,
        array $options = []
    ): string {
        return $this->uploadImage($file, $folder, $options);
    }

    /**
     * Upload and process an image
     */
    public function uploadImage(
        UploadedFile $file,
        string $folder,
        array $options = []
    ): string {
        $options = array_merge([
            'width' => null,
            'height' => null,
            'quality' => 85,
            'format' => 'webp',
            'maintain_aspect' => true,
        ], $options);

        // Generate unique filename
        $filename = $this->generateFilename($file, $options['format']);
        $path = "{$folder}/{$filename}";

        // Process image if Intervention Image is available
        if (class_exists(Image::class) && ($options['width'] || $options['height'])) {
            $image = Image::read($file);
            
            // Resize if dimensions specified
            if ($options['width'] || $options['height']) {
                if ($options['maintain_aspect']) {
                    $image->scale($options['width'], $options['height']);
                } else {
                    $image->cover($options['width'], $options['height']);
                }
            }

            // Encode to format
            $encoded = $image->toWebp($options['quality']);
            
            // Store
            Storage::disk($this->disk)->put($path, $encoded);
        } else {
            // Simple upload without processing
            $path = $file->storeAs($folder, $filename, $this->disk);
        }

        return $path;
    }

    /**
     * Upload a logo image (WebP compressé, 512 px max : affiché en petit et sert d'icône PWA)
     */
    public function uploadLogo(UploadedFile $file, int $restaurantId): string
    {
        return $this->uploadOptimized($file, "restaurants/{$restaurantId}/logo", 512);
    }

    /**
     * Upload a banner image (WebP compressé, 1200 px max)
     */
    public function uploadBanner(UploadedFile $file, int $restaurantId): string
    {
        return $this->uploadOptimized($file, "restaurants/{$restaurantId}/banner", ImageOptimizer::MAX_DIMENSION);
    }

    /**
     * Stocke l'image en WebP compressé (≤ $maxDimension px, < 150 Ko — ImageOptimizer).
     * Si GD ne sait pas la lire, le fichier d'origine est stocké tel quel avec sa vraie extension.
     * (Intervention Image n'est pas installé : uploadImage() ne redimensionne pas.)
     */
    public function uploadOptimized(UploadedFile $file, string $folder, int $maxDimension = ImageOptimizer::MAX_DIMENSION): string
    {
        $webp = app(ImageOptimizer::class)->toWebp((string) file_get_contents($file->getRealPath()), $maxDimension);

        if ($webp === null) {
            return $file->storeAs($folder, $this->generateFilename($file), $this->disk);
        }

        $path = "{$folder}/" . Str::uuid() . '.webp';
        Storage::disk($this->disk)->put($path, $webp);

        return $path;
    }

    /**
     * Upload a dish image
     */
    public function uploadDishImage(UploadedFile $file, int $restaurantId): string
    {
        return $this->uploadImage($file, "restaurants/{$restaurantId}/dishes", [
            'width' => 800,
            'height' => 600,
            'maintain_aspect' => false,
        ]);
    }

    /**
     * Upload an ingredient image
     */
    public function uploadIngredientImage(UploadedFile $file, int $restaurantId): string
    {
        return $this->uploadImage($file, "restaurants/{$restaurantId}/ingredients", [
            'width' => 400,
            'height' => 400,
            'maintain_aspect' => false,
        ]);
    }

    /**
     * Upload a category image
     */
    public function uploadCategoryImage(UploadedFile $file, int $restaurantId): string
    {
        return $this->uploadImage($file, "restaurants/{$restaurantId}/categories", [
            'width' => 600,
            'height' => 400,
            'maintain_aspect' => false,
        ]);
    }

    /**
     * Upload an avatar
     */
    public function uploadAvatar(UploadedFile $file, int $userId): string
    {
        return $this->uploadImage($file, "users/{$userId}/avatar", [
            'width' => 256,
            'height' => 256,
            'maintain_aspect' => false,
        ]);
    }

    /**
     * Delete a file
     */
    public function delete(?string $path): bool
    {
        if (!$path) {
            return true;
        }

        return Storage::disk($this->disk)->delete($path);
    }

    /**
     * Delete multiple files
     */
    public function deleteMany(array $paths): void
    {
        foreach ($paths as $path) {
            $this->delete($path);
        }
    }

    /**
     * Replace a file (delete old, upload new)
     */
    public function replace(
        ?string $oldPath,
        UploadedFile $newFile,
        string $folder,
        array $options = []
    ): string {
        // Delete old file
        $this->delete($oldPath);

        // Upload new file
        return $this->uploadImage($newFile, $folder, $options);
    }

    /**
     * Generate unique filename.
     * L'extension est toujours dérivée du format options (défaut 'webp') ou du MIME type réel
     * du fichier — jamais de getClientOriginalExtension() qui est contrôlée par le client.
     */
    protected function generateFilename(UploadedFile $file, string $extension = null): string
    {
        if ($extension === null || $extension === '') {
            // Dériver l'extension depuis le vrai MIME type du fichier
            $mime = $file->getMimeType() ?? '';
            $extension = match (true) {
                str_contains($mime, 'jpeg') => 'jpg',
                str_contains($mime, 'png')  => 'png',
                str_contains($mime, 'gif')  => 'gif',
                str_contains($mime, 'webp') => 'webp',
                str_contains($mime, 'svg')  => 'svg',
                str_contains($mime, 'pdf')  => 'pdf',
                default                     => 'bin',
            };
        }

        $uuid = Str::uuid();

        return "{$uuid}.{$extension}";
    }

    /**
     * Get file URL
     */
    public function getUrl(?string $path): ?string
    {
        if (!$path) {
            return null;
        }

        return Storage::disk($this->disk)->url($path);
    }

    /**
     * Check if file exists
     */
    public function exists(?string $path): bool
    {
        if (!$path) {
            return false;
        }

        return Storage::disk($this->disk)->exists($path);
    }

    /**
     * Move file from temporary location to final location
     */
    public function moveFromTemp(string $tempPath, string $finalFolder): string
    {
        if (!Storage::disk($this->disk)->exists($tempPath)) {
            throw new \Exception("Temporary file not found: {$tempPath}");
        }

        // Get filename from temp path
        $filename = basename($tempPath);
        $finalPath = "{$finalFolder}/{$filename}";

        // Move file
        Storage::disk($this->disk)->move($tempPath, $finalPath);

        return $finalPath;
    }
}

