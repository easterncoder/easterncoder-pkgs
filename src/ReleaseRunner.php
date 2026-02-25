<?php

declare(strict_types=1);

namespace EasterncoderPkgs;

/**
 * Runs release automation for repositories using release-please.
 */
final class ReleaseRunner {
	/**
	 * Executes the release flow.
	 *
	 * @param array<int,string> $args Command line arguments.
	 * @return int
	 */
	public function run( array $args = array() ): int {
		$options = $this->parseOptions( $args );
		if ( true === $options['help'] ) {
			$this->printUsage();
			return 0;
		}

		$this->ensureBinaryExists( 'git' );
		$this->ensureBinaryExists( 'gh' );

		$branch = $this->mustRun( array( 'git', 'rev-parse', '--abbrev-ref', 'HEAD' ), 'Unable to detect current git branch.' );
		if ( 'main' !== $branch ) {
			fwrite( STDERR, "Run this command from main. Current branch: {$branch}\n" );
			return 1;
		}

		$status = $this->mustRun( array( 'git', 'status', '--porcelain' ), 'Unable to check git status.' );
		if ( '' !== $status ) {
			fwrite( STDERR, "Working tree is not clean. Commit or stash changes first.\n" );
			return 1;
		}

		if ( '' !== $options['version'] ) {
			echo "Creating Release-As commit for {$options['version']}...\n";
			$this->createReleaseAsCommit( $options['version'] );
		}

		$repoSlug = $this->detectRepoSlug();

		$timeoutSeconds = (int) ( getenv( 'RELEASE_PR_WAIT_SECONDS' ) ?: '180' );
		$pollSeconds    = (int) ( getenv( 'RELEASE_PR_POLL_SECONDS' ) ?: '5' );

		echo "Pushing main to origin...\n";
		$this->mustRun( array( 'git', 'push', 'origin', 'main' ), 'Failed to push main to origin.' );

		echo "Looking for release PR in {$repoSlug}...\n";
		$prNumber = $this->waitForReleasePr( $repoSlug, $timeoutSeconds, $pollSeconds );
		$prUrl    = $this->mustRun(
			array( 'gh', 'pr', 'view', '-R', $repoSlug, $prNumber, '--json', 'url', '--jq', '.url' ),
			'Failed to read release PR URL.'
		);

		echo "Merging release PR {$prNumber} ({$prUrl})...\n";
		$this->mustRun( array( 'gh', 'pr', 'merge', '-R', $repoSlug, $prNumber, '--merge' ), 'Failed to merge release PR.' );

		echo "Release flow complete.\n";
		return 0;
	}

	/**
	 * Parses command line options for the release command.
	 *
	 * @param array<int,string> $args Raw command line arguments.
	 * @return array{help:bool,version:string}
	 */
	private function parseOptions( array $args ): array {
		$options = array(
			'help'    => false,
			'version' => '',
		);

		$argCount = count( $args );
		for ( $index = 0; $index < $argCount; $index++ ) {
			$argument = $args[ $index ];

			if ( '--help' === $argument || '-h' === $argument ) {
				$options['help'] = true;
				continue;
			}

			if ( str_starts_with( $argument, '--version=' ) ) {
				$this->ensureVersionNotSet( $options['version'] );
				$options['version'] = substr( $argument, strlen( '--version=' ) );
				continue;
			}

			if ( '--version' === $argument ) {
				$this->ensureVersionNotSet( $options['version'] );
				if ( ! isset( $args[ $index + 1 ] ) || str_starts_with( $args[ $index + 1 ], '--' ) ) {
					fwrite( STDERR, "--version requires a value.\n" );
					$this->printUsage();
					exit( 1 );
				}

				$options['version'] = $args[ $index + 1 ];
				$index++;
				continue;
			}

			fwrite( STDERR, "Unknown option: {$argument}\n" );
			$this->printUsage();
			exit( 1 );
		}

		if ( '' !== $options['version'] && ! $this->isValidVersion( $options['version'] ) ) {
			fwrite( STDERR, "Invalid version: {$options['version']}. Use SemVer (for example 1.2.3 or 1.2.3-beta.1).\n" );
			exit( 1 );
		}

		return $options;
	}

	/**
	 * Prevents duplicate version arguments from being accepted.
	 *
	 * @param string $version Current parsed version value.
	 * @return void
	 */
	private function ensureVersionNotSet( string $version ): void {
		if ( '' !== $version ) {
			fwrite( STDERR, '--version can only be set once.' . "\n" );
			exit( 1 );
		}
	}

	/**
	 * Validates a SemVer string for Release-As usage.
	 *
	 * @param string $version Proposed version value.
	 * @return bool
	 */
	private function isValidVersion( string $version ): bool {
		$pattern = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/';
		return 1 === preg_match( $pattern, $version );
	}

	/**
	 * Creates an empty commit with a Release-As footer.
	 *
	 * @param string $version Version that release-please should honor.
	 * @return void
	 */
	private function createReleaseAsCommit( string $version ): void {
		$this->mustRun(
			array(
				'git',
				'commit',
				'--allow-empty',
				'-m',
				"chore(release): force version {$version}",
				'-m',
				"Release-As: {$version}",
			),
			'Failed to create Release-As commit.'
		);
	}

	/**
	 * Prints command usage details.
	 *
	 * @return void
	 */
	private function printUsage(): void {
		echo "Usage: easterncoder-release [--version <x.y.z>] [--help]\n";
		echo "Options:\n";
		echo "  --version <x.y.z>  Create an empty commit with 'Release-As: <x.y.z>'.\n";
		echo "  --help             Show this help message.\n";
	}

	/**
	 * Waits for a release PR and returns its number.
	 *
	 * @param string $repoSlug GitHub owner/repo.
	 * @param int    $timeoutSeconds Max wait seconds.
	 * @param int    $pollSeconds Poll interval seconds.
	 * @return string
	 */
	private function waitForReleasePr( string $repoSlug, int $timeoutSeconds, int $pollSeconds ): string {
		$deadline = time() + $timeoutSeconds;

		do {
			$number = $this->getReleasePrNumber( $repoSlug );
			if ( '' !== $number ) {
				return $number;
			}

			echo "Waiting for release PR...\n";
			sleep( $pollSeconds );
		} while ( time() < $deadline );

		fwrite( STDERR, "No release PR found within {$timeoutSeconds} seconds.\n" );
		exit( 1 );
	}

	/**
	 * Finds the current release PR number.
	 *
	 * @param string $repoSlug GitHub owner/repo.
	 * @return string
	 */
	private function getReleasePrNumber( string $repoSlug ): string {
		$command = array(
			'gh',
			'pr',
			'list',
			'-R',
			$repoSlug,
			'--state',
			'open',
			'--search',
			'chore(main): release in:title',
			'--json',
			'number',
			'--jq',
			'.[0].number // ""',
		);

		return trim( $this->mustRun( $command, 'Failed to query release PRs.' ) );
	}

	/**
	 * Detects owner/repo from origin remote URL.
	 *
	 * @return string
	 */
	private function detectRepoSlug(): string {
		$remote = $this->mustRun( array( 'git', 'remote', 'get-url', 'origin' ), 'Unable to read origin remote URL.' );

		if ( preg_match( '#github\.com[:/]([^/]+/[^/.]+)(?:\.git)?$#', $remote, $matches ) ) {
			return $matches[1];
		}

		fwrite( STDERR, "Unable to parse GitHub repo slug from origin URL: {$remote}\n" );
		exit( 1 );
	}

	/**
	 * Ensures required binaries are available.
	 *
	 * @param string $binary Binary name.
	 * @return void
	 */
	private function ensureBinaryExists( string $binary ): void {
		exec( 'command -v ' . escapeshellarg( $binary ) . ' >/dev/null 2>&1', $output, $exitCode );
		if ( 0 !== $exitCode ) {
			fwrite( STDERR, "{$binary} is required but not found in PATH.\n" );
			exit( 1 );
		}
	}

	/**
	 * Executes a command and returns stdout.
	 *
	 * @param array<int,string> $command Command parts.
	 * @param string            $errorMessage Error to show on failure.
	 * @return string
	 */
	private function mustRun( array $command, string $errorMessage ): string {
		$escapedCommand = implode(
			' ',
			array_map(
				static function ( string $part ): string {
					return escapeshellarg( $part );
				},
				$command
			)
		);

		$output   = array();
		$exitCode = 0;
		exec( $escapedCommand . ' 2>&1', $output, $exitCode );

		if ( 0 !== $exitCode ) {
			$message = trim( implode( "\n", $output ) );
			fwrite( STDERR, $errorMessage . "\n" . $message . "\n" );
			exit( 1 );
		}

		return trim( implode( "\n", $output ) );
	}
}
