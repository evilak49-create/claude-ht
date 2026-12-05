<?php

namespace App\Filament\Resources\RentalProjectResource\Pages;

use App\Filament\Resources\RentalProjectResource;
use App\Models\RentalProject;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditRentalProject extends EditRecord
{
    protected static string $resource = RentalProjectResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): RentalProject {
            $record->update(RentalProjectResource::normalize($data));
            RentalProjectResource::publish($record);

            return $record;
        }, 3);
    }
}
