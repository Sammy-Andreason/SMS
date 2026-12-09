<?php

declare(strict_types=1);

namespace App\Platform\Identity\Console;

use App\Platform\Identity\LocalSignIn;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/**
 * `dev:sign-in-link {email} [--school=]`: prints a one-time staff web sign-in link for a browser test (LocalSignIn).
 * Refuses outside the local environment. The link is the only line printed, so a script can read it.
 */
final class LocalSignInLink extends Command
{
    protected $name = 'dev:sign-in-link';

    protected function configure(): void
    {
        parent::configure();

        $this->setDescription(__('identity.local_sign_in.description'));
        $this->addArgument('email', InputArgument::REQUIRED, __('identity.local_sign_in.email_argument'));
        $this->addOption('school', null, InputOption::VALUE_REQUIRED, __('identity.local_sign_in.school_option'));
    }

    public function handle(LocalSignIn $local): int
    {
        if (! $local->allowed()) {
            $this->components->error(__('identity.local_sign_in.local_only'));

            return self::FAILURE;
        }

        $school = $this->option('school');
        $url = $local->link($this->argument('email'), is_string($school) && $school !== '' ? $school : null);

        if ($url === null) {
            $this->components->error(__('identity.local_sign_in.refused'));

            return self::FAILURE;
        }

        $this->line($url);

        return self::SUCCESS;
    }
}
