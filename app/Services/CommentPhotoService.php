<?php

namespace App\Services;

use App\Models\Comment;
use App\Models\CommentPhoto;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Photos on a site note (project comment). Only its author adds them. */
class CommentPhotoService
{
    public const MAX_PER_COMMENT = 10;

    public function store(User $user, Comment $comment, UploadedFile $file): CommentPhoto
    {
        abort_unless($comment->user_id === $user->id && $comment->project?->isAccessibleTo($user), 403);
        Validator::make(['file' => $file], ['file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:20480']])->validate();

        $extension = strtolower($file->extension());
        $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        abort_unless(isset($allowed[$extension]) && $allowed[$extension] === $file->getMimeType(), 422, 'Choose a JPG, PNG or WebP photo.');

        $sha256 = hash_file('sha256', $file->getRealPath());
        abort_if($sha256 === false, 422, 'The photo could not be read.');

        // The phone may send the same photo again after a lost response.
        $existing = $comment->photos()->where('sha256', $sha256)->first();
        if ($existing) {
            return $existing;
        }
        abort_if($comment->photos()->count() >= self::MAX_PER_COMMENT, 422, 'A note can have up to '.self::MAX_PER_COMMENT.' photos.');

        $disk = config('filesystems.disks.private') ? 'private' : 'local';
        $path = app(FileCompressor::class)->storeImage(
            $file, 'comment-photos', FileCompressor::SCAN_MAX_SIDE, false, $disk, (string) Str::uuid()
        );
        $mime = match (strtolower((string) pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        try {
            return $comment->photos()->create([
                'uploaded_by' => $user->id, 'original_filename' => $file->getClientOriginalName(),
                'mime_type' => $mime, 'file_size' => Storage::disk($disk)->size($path),
                'storage_path' => $path, 'storage_disk' => $disk, 'sha256' => $sha256,
            ]);
        } catch (\Throwable $exception) {
            Storage::disk($disk)->delete($path);
            throw $exception;
        }
    }

    /** Remove the stored files of a comment's photos (the rows go with the comment). */
    public function deleteFiles(Comment $comment): void
    {
        foreach ($comment->photos as $photo) {
            if (in_array($photo->storage_disk, ['private', 'local'], true) && str_starts_with($photo->storage_path, 'comment-photos/')) {
                Storage::disk($photo->storage_disk)->delete($photo->storage_path);
            }
        }
    }

    /** Stream a photo to someone who can open its project. */
    public function response(User $user, CommentPhoto $photo)
    {
        abort_unless($photo->comment?->project?->isAccessibleTo($user), 404);
        abort_unless(in_array($photo->storage_disk, ['private', 'local'], true)
            && str_starts_with($photo->storage_path, 'comment-photos/')
            && Storage::disk($photo->storage_disk)->exists($photo->storage_path), 404);

        return Storage::disk($photo->storage_disk)->response($photo->storage_path, null, [
            'Content-Type' => $photo->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
