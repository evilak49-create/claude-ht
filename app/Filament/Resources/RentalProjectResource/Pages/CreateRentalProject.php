<?php

namespace App\Filament\Resources\RentalProjectResource\Pages;

use App\Filament\Resources\RentalProjectResource;
use App\Models\RentalProject;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateRentalProject extends CreateRecord
{
    protected static string $resource = RentalProjectResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): RentalProject {
            $record = RentalProject::query()->create(RentalProjectResource::normalize($data));
            RentalProjectResource::publish($record);

            return $record;
        }, 3);
    }
}
