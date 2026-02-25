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
	 * @return int
	 */
	public function run(): int {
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
		$process = new Process( array( 'command', '-v', $binary ) );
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
