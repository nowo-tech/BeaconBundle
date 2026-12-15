<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Command;

use Nowo\BeaconBundle\Connection\BeaconConnectionTester;
use Nowo\BeaconBundle\Dsn\DsnCheck;
use Nowo\BeaconBundle\Dsn\DsnPolicy;
use Nowo\BeaconBundle\Dsn\DsnPolicyChecker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console probe for Symfony Beacon connectivity using the configured DSN.
 *
 * 1.28.0: with `--check-only` it applies `nowo_beacon.dsn_policy` to the DSN and, when remote Messenger commands are
 * enabled, to the worker key. A missing or invalid value is printed with its reason (never the value); the exit code is
 * non-zero only when the policy for that problem is `fail` (the deploy / CI gate), zero for `ignore` and `warn`.
 */
#[AsCommand(
    name: 'nowo:beacon:test',
    description: 'Test connectivity to Symfony Beacon using the configured BEACON_DSN',
)]
final class TestConnectionCommand extends Command
{
    public function __construct(
        private readonly BeaconConnectionTester $tester,
        private readonly ?DsnPolicyChecker $dsnPolicy = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'check-only',
                null,
                InputOption::VALUE_NONE,
                'Validate and display the DSN target without sending an Envelope',
            )
            ->addOption(
                'message',
                'm',
                InputOption::VALUE_REQUIRED,
                'Message body for the test event',
                'BeaconBundle connection test',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io        = new SymfonyStyle($input, $output);
        $checkOnly = (bool) $input->getOption('check-only');
        $message   = (string) $input->getOption('message');

        $policyFails = false;
        if ($checkOnly && $this->dsnPolicy?->isEnabled() === true) {
            [$dsnUsable, $policyFails] = $this->applyDsnPolicy($io, $this->dsnPolicy->checks());
            if (!$dsnUsable) {
                return $policyFails ? Command::FAILURE : Command::SUCCESS;
            }
        }

        $result = $this->tester->test($checkOnly, $message);

        $target = $result->getTarget();
        if ($target !== []) {
            $io->definitionList(
                ['Origin' => $target['origin'] ?? ''],
                ['Project' => $target['project_id'] ?? ''],
                ['Public key' => $target['public_key'] ?? ''],
                ['Envelope URL' => $target['envelope_url'] ?? ''],
                ['Reporting enabled' => ($target['reporting_enabled'] ?? false) ? 'yes' : 'no'],
            );
        }

        if ($result->getEventId() !== null) {
            $io->writeln('Event id: <info>' . $result->getEventId() . '</info>');
        }

        if ($result->getHttpStatus() !== null) {
            $io->writeln('HTTP status: <info>' . $result->getHttpStatus() . '</info>');
        }

        if ($result->isSuccess()) {
            $io->success($result->getMessage());

            return $policyFails ? Command::FAILURE : Command::SUCCESS;
        }

        $io->error($result->getMessage());

        return Command::FAILURE;
    }

    /**
     * Print every policy check; whether the DSN is usable and whether any check fails under the policy.
     *
     * @param list<DsnCheck> $checks
     *
     * @return array{0: bool, 1: bool}
     */
    private function applyDsnPolicy(SymfonyStyle $io, array $checks): array
    {
        $dsnUsable = true;
        $fails     = false;
        foreach ($checks as $check) {
            if (!$check->isProblem()) {
                if ($check->subject === DsnCheck::SUBJECT_WORKER_KEY) {
                    $io->writeln($check->describe());
                }

                continue;
            }

            if ($check->subject === DsnCheck::SUBJECT_DSN) {
                $dsnUsable = false;
            }

            if ($check->fails()) {
                $io->error($check->describe());
                $fails = true;
            } elseif ($check->action === DsnPolicy::WARN) {
                $io->warning($check->describe());
            } else {
                $io->note($check->describe());
            }
        }

        return [$dsnUsable, $fails];
    }
}
