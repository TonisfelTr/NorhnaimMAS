<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\MedicalOrganizationResource\Pages;
use App\Models\MedicalOrganization;
use App\Models\MedicalOrganizationLicense;
use App\Services\MedicalOrganizationReviewService;
use DomainException;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class MedicalOrganizationResource extends Resource
{
    protected static ?string $model = MedicalOrganization::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-office-2';
    protected static ?string $navigationGroup = 'Регистрация';
    protected static ?string $navigationLabel = 'Медицинские организации';
    protected static ?string $pluralLabel = 'Медицинские организации';
    protected static ?string $modelLabel = 'Медицинская организация';
    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')
                ->label('Наименование')
                ->disabled(),
            Forms\Components\TextInput::make('inn')
                ->label('ИНН')
                ->disabled(),
            Forms\Components\TextInput::make('ogrn')
                ->label('ОГРН/ОГРНИП')
                ->disabled(),
            Forms\Components\Textarea::make('legal_address')
                ->label('Юридический адрес')
                ->disabled(),
            Forms\Components\Textarea::make('rejection_reason')
                ->label('Причина отклонения')
                ->disabled(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Организация')
                    ->searchable()
                    ->sortable()
                    ->description(fn (MedicalOrganization $record): string =>
                        $record->organization_type === 'individual_entrepreneur'
                            ? 'Индивидуальный предприниматель'
                            : 'Юридическое лицо'
                    )
                    ->wrap(),

                Tables\Columns\TextColumn::make('inn')
                    ->label('ИНН')
                    ->searchable(),

                Tables\Columns\TextColumn::make('ogrn')
                    ->label('ОГРН/ОГРНИП')
                    ->searchable(),

                Tables\Columns\TextColumn::make('clinics_count')
                    ->label('Клиник')
                    ->counts('clinics'),

                Tables\Columns\TextColumn::make('licenses_count')
                    ->label('Лицензий')
                    ->counts('licenses'),

                Tables\Columns\TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'draft' => 'Черновик',
                        'pending_review' => 'На проверке',
                        'active' => 'Подтверждена',
                        'rejected' => 'Отклонена',
                        'suspended' => 'Приостановлена',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'active' => 'success',
                        'pending_review' => 'warning',
                        'rejected' => 'danger',
                        'suspended' => 'gray',
                        default => 'info',
                    }),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Дата заявки')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
            ])
            ->actions([
                Tables\Actions\Action::make('download_license')
                    ->label('Документ лицензии')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('gray')
                    ->url(function (MedicalOrganization $record): ?string {
                        $license = $record->licenses->first(
                            fn (MedicalOrganizationLicense $item): bool => $item->licenseDocument() !== null
                        );

                        return $license
                            ? route('platform.organizations.licenses.document', [$record, $license])
                            : null;
                    })
                    ->openUrlInNewTab()
                    ->visible(fn (MedicalOrganization $record): bool =>
                        $record->licenses->contains(
                            fn (MedicalOrganizationLicense $license): bool => $license->licenseDocument() !== null
                        )
                    ),

                Tables\Actions\Action::make('registry_checks')
                    ->label('Проверки реестров')
                    ->icon('heroicon-o-clipboard-document-check')
                    ->url(fn (MedicalOrganization $record): string => route('registration.review.registry.show',['organization',$record->id]))
                    ->openUrlInNewTab()
                    ->visible(fn (MedicalOrganization $record): bool =>
                        config('registration_registry.enabled') && auth()->user()
                        && \App\Services\RegistrationRegistryReview::canAdmin(auth()->user())
                        && $record->status === MedicalOrganization::STATUS_PENDING_REVIEW
                        && (int)$record->created_by_user_id !== (int)auth()->id()),

                Tables\Actions\Action::make('approve')
                    ->label('Одобрить')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Подтвердить медицинскую организацию?')
                    ->modalDescription('Подтвердите только после сверки ЕГРЮЛ/ЕГРИП, действующей лицензии, адресов, разрешённых работ и полномочий заявителя. Проверка документов в форме не заменяет проверку официальных реестров. Организация и её клиники получат активный статус.')
                    ->visible(fn (MedicalOrganization $record): bool =>
                        auth()->user()?->hasRole('admins') && $record->status === MedicalOrganization::STATUS_PENDING_REVIEW
                    )
                    ->action(function (MedicalOrganization $record): void {
                        try {
                            app(MedicalOrganizationReviewService::class)
                                ->approve($record, auth()->user());

                            Notification::make()
                                ->title('Организация подтверждена')
                                ->success()
                                ->send();
                        } catch (Throwable $exception) {
                            report($exception);

                            Notification::make()
                                ->title('Не удалось подтвердить организацию')
                                ->body($exception instanceof DomainException
                                    ? $exception->getMessage()
                                    : 'Произошла внутренняя ошибка. Подробности записаны в журнал.')
                                ->danger()
                                ->send();
                        }
                    }),

                Tables\Actions\Action::make('reject')
                    ->label('Отклонить')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->form([
                        Forms\Components\Textarea::make('reason')
                            ->label('Причина отклонения')
                            ->required()
                            ->minLength(5)
                            ->maxLength(5000),
                    ])
                    ->visible(fn (MedicalOrganization $record): bool =>
                        auth()->user()?->hasRole('admins') && $record->status === MedicalOrganization::STATUS_PENDING_REVIEW
                    )
                    ->action(function (MedicalOrganization $record, array $data): void {
                        try {
                            app(MedicalOrganizationReviewService::class)
                                ->reject($record, auth()->user(), $data['reason']);

                            Notification::make()
                                ->title('Заявка отклонена')
                                ->success()
                                ->send();
                        } catch (Throwable $exception) {
                            report($exception);

                            Notification::make()
                                ->title('Не удалось отклонить заявку')
                                ->body($exception instanceof DomainException
                                    ? $exception->getMessage()
                                    : 'Произошла внутренняя ошибка. Подробности записаны в журнал.')
                                ->danger()
                                ->send();
                        }
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            ->striped();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['clinics', 'licenses.media', 'memberships']);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMedicalOrganizations::route('/'),
        ];
    }
}
