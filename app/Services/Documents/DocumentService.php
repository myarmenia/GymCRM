<?php

namespace App\Services\Documents;

use App\Interfaces\Documents\DocumentInterface;
use App\Interfaces\Users\UserInterface;
use App\Models\Document;
use App\Models\Person;
use App\Models\Partner;
use App\Services\Partners\PartnerService;
use App\Services\FileUploadService;
use App\Services\ModelService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class DocumentService
{

    public function __construct(
        protected DocumentInterface $documentRepository,
        protected ModelService $modelService,
        protected FileUploadService $fileService
        )
    {
    }

    public function uploadDocuments(array $dtos, int|string $ownerId, $ownerType)
    {

        $owner = $this->modelService->find($ownerType, $ownerId);

        if (config('permission.teams') && $owner instanceof Partner) {
            app(PartnerService::class)->authorize('partners.update', $owner);
        }

        if (config('permission.teams') && $owner instanceof Person) {
            app(\App\Services\People\MemberAccessService::class)->authorize(auth()->user(), 'members.update', $owner);
        }

        $folder = 'documents/' . strtolower(class_basename($owner)) . '/' . $owner->uuid;

        return collect($dtos)->map(function ($dto) use ($owner, $folder) {

            $filePath = $dto->file instanceof UploadedFile
                ? $this->fileService->upload($dto->file, $folder)
                : $dto->file;

            return $owner->documents()->create([
                'gym_id' => config('permission.teams') && $owner instanceof Person ? auth()->user()->gym_id : $owner->gym_id,
                'type' => $dto->type,
                'file_path' => $filePath,
                'status' => $dto->status ?? 'active',
            ]);
        })->all();

    }

    public function getOwnerDocuments(int|string $ownerId, string $ownerType): Collection
    {
        $owner = $this->modelService->find($ownerType, $ownerId);
        if (config('permission.teams') && $owner instanceof Partner) {
            $access = app(\App\Services\Access\AccessService::class);
            abort_unless($access->allows(auth()->user(), 'partners.view', $owner->gym)
                || $access->allows(auth()->user(), 'partners.update', $owner->gym), 403);
        }

        if (config('permission.teams') && $owner instanceof Person) {
            $flags = app(\App\Services\People\MemberAccessService::class)->capabilities(auth()->user(), $owner);
            abort_unless($flags['profile'] || $flags['update'], 403);
        }

        if (config('permission.teams') && $owner instanceof Person && ! auth()->user()->hasRole('owner')) {
            return $owner->documents()->where(fn ($q) => $q->whereNull('gym_id')->orWhere('gym_id', auth()->user()->gym_id))->get();
        }

        return $owner->documents;
    }

    public function deleteDocument(Document $document)
    {
        if (config('permission.teams') && $document->owner_type === (new Partner)->getMorphClass()) {
            $partner = $document->owner;
            abort_unless($partner instanceof Partner, 404);
            app(PartnerService::class)->authorize('partners.update', $partner);
        }

        if (config('permission.teams') && $document->owner_type === (new Person)->getMorphClass()) {
            $person = $document->owner;
            abort_unless($person instanceof Person, 404);
            app(\App\Services\People\MemberAccessService::class)->authorize(auth()->user(), 'members.update', $person);
            abort_unless(auth()->user()->hasRole('owner') || $document->gym_id === null
                || (int) $document->gym_id === (int) auth()->user()->gym_id, 403);
        }

        if ($document->file_path && Storage::disk('public')->exists($document->file_path)) {
            Storage::disk('public')->delete($document->file_path);
        }

        return $document->delete();

    }




}
