<?php

namespace App\Services;

use App\Models\OrderPaymentProof;
use App\Utils\ImageManager;
use Illuminate\Http\UploadedFile;

class OrderPaymentProofService
{
    /**
     * Keeps the transfer screenshot uploaded by whoever marked the order paid online.
     */
    public function store(int $orderId, UploadedFile $image, string $uploadedByType, ?int $uploadedById, ?string $uploadedByName): OrderPaymentProof
    {
        return $this->attachUploadedImage(
            orderId: $orderId,
            imageName: $this->uploadImage(image: $image),
            uploadedByType: $uploadedByType,
            uploadedById: $uploadedById,
            uploadedByName: $uploadedByName,
        );
    }

    /**
     * Saves the screenshot file; call it before creating an order so a failed upload stops the checkout instead of an order without its proof.
     */
    public function uploadImage(UploadedFile $image): string
    {
        return ImageManager::upload(OrderPaymentProof::IMAGE_DIRECTORY.'/', 'webp', $image);
    }

    public function attachUploadedImage(int $orderId, string $imageName, string $uploadedByType, ?int $uploadedById, ?string $uploadedByName): OrderPaymentProof
    {
        return OrderPaymentProof::create([
            'order_id' => $orderId,
            'image' => $imageName,
            'storage' => config('filesystems.disks.default') ?? 'public',
            'uploaded_by_type' => $uploadedByType,
            'uploaded_by_id' => $uploadedById,
            'uploaded_by_name' => $uploadedByName,
        ]);
    }
}
