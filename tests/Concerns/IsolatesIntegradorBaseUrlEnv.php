<?php

declare(strict_types=1);

namespace MelhorEnvio\Tests\Concerns;

use MelhorEnvio\Support\MelhorIntegradorBaseUrl;

trait IsolatesIntegradorBaseUrlEnv {

	private $originalIntegradorBaseUrlEnv;

	protected function isolateIntegradorBaseUrlEnv(): void {
		$this->originalIntegradorBaseUrlEnv = getenv( MelhorIntegradorBaseUrl::ENV );
		putenv( MelhorIntegradorBaseUrl::ENV );
	}

	protected function restoreIntegradorBaseUrlEnv(): void {
		putenv( $this->originalIntegradorBaseUrlEnv === false ? MelhorIntegradorBaseUrl::ENV : MelhorIntegradorBaseUrl::ENV . '=' . $this->originalIntegradorBaseUrlEnv );
	}
}
