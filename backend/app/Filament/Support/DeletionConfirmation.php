<?php

namespace App\Filament\Support;

use App\Enums\DeletionMode;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Validation\Rule;

/**
 * The two fields every admin delete modal asks for.
 *
 * Both are ordinary form fields of the action's modal, so Livewire validates
 * them on the server before the action runs: replaying the call without them,
 * or with a forged value, fails validation exactly like typing them wrong. The
 * confirmation word is an exact, case-sensitive match — `delete`, `DELETE` and
 * `Delet` are all refused.
 */
final class DeletionConfirmation
{
    public const PHRASE = 'Delete';

    public const MODE_FIELD = 'deletion_type';

    public const CONFIRMATION_FIELD = 'confirmation';

    /**
     * @return list<Component>
     */
    public static function fields(): array
    {
        return [
            self::modeField(),
            self::confirmationField(),
        ];
    }

    public static function modeField(): Radio
    {
        return Radio::make(self::MODE_FIELD)
            ->label('Deletion type')
            ->options([
                DeletionMode::Soft->value => DeletionMode::Soft->label(),
                DeletionMode::Permanent->value => DeletionMode::Permanent->label(),
            ])
            ->descriptions([
                DeletionMode::Soft->value => 'The data is hidden from the system and kept in the database.',
                DeletionMode::Permanent->value => 'The data is erased and cannot be recovered.',
            ])
            ->default(DeletionMode::Soft->value)
            ->required()
            ->rule(Rule::enum(DeletionMode::class));
    }

    public static function confirmationField(): TextInput
    {
        return TextInput::make(self::CONFIRMATION_FIELD)
            ->label('Type "'.self::PHRASE.'" to confirm')
            ->required()
            ->rule(Rule::in([self::PHRASE]))
            ->autocomplete(false);
    }
}
