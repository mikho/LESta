<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Provisioning\SignerPasskey;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Laravel\Passkeys\Passkey;

/**
 * Prints a panel passkey in the file form "lesta-signer passkey add FILE" reads, for putting the
 * first passkey on the operation signer's list from the shell. Later ones are added on the
 * Security page, confirmed with a passkey the signer already accepts.
 */
class ExportSignerPasskey extends Command
{
    /**
     * @var string
     */
    protected $signature = 'lesta:passkey:export {passkey? : The passkey\'s ID; without it, the passkeys are listed}';

    /**
     * @var string
     */
    protected $description = 'Print a passkey for "lesta-signer passkey add", or list the passkeys to choose from.';

    public function handle(): int
    {
        $id = $this->argument('passkey');

        if ($id === null) {
            $rows = [];

            foreach (Passkey::query()->orderBy('id')->get() as $passkey) {
                $rows[] = [$passkey->id, User::query()->find($passkey->user_id)?->email, $passkey->name, SignerPasskey::name($passkey)];
            }

            $this->table(['ID', 'User', 'Name', 'Signer name'], $rows);

            return self::SUCCESS;
        }

        $passkey = is_string($id) && ctype_digit($id) ? Passkey::query()->whereKey((int) $id)->first() : null;

        if ($passkey === null) {
            $this->error('There is no passkey '.(is_string($id) ? $id : '').'.');

            return self::FAILURE;
        }

        try {
            foreach (explode("\n", rtrim(SignerPasskey::exportText($passkey))) as $line) {
                $this->line($line);
            }
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
