<?php
namespace Durabl\Plugin;

defined( 'ABSPATH' ) || exit;

class Container {

	/** @var mixed[] */
	private $bindings = array();
	/** @var mixed[] */
	private $instances = array();
	/** @var mixed[] */
	private $resolving = array();

	/**
	 * Registers `$id` as one shared instance, built by `$factory` or autowired.
	 *
	 * @param (callable(self): object)|null $factory Builds the service from this container.
	 */
	public function singleton( string $id, ?callable $factory = null ): void {
		$this->bindings[ $id ] = array(
			'factory'   => $factory,
			'singleton' => true,
		);
	}

	/**
	 * Registers `$id` as a new instance on every resolution, built by `$factory`.
	 *
	 * @param callable(self): object $factory Builds the service from this container.
	 */
	public function bind( string $id, callable $factory ): void {
		$this->bindings[ $id ] = array(
			'factory'   => $factory,
			'singleton' => false,
		);
	}

	/**
	 * The service `$id`: its cached instance, its binding's product, or an autowired one.
	 *
	 * @template T of object
	 * @param class-string<T> $id
	 * @return T
	 */
	public function make( string $id ) {
		if ( isset( $this->instances[ $id ] ) ) {
			return $this->instances[ $id ];
		}

		if ( isset( $this->bindings[ $id ] ) ) {
			$binding  = $this->bindings[ $id ];
			$instance = null !== $binding['factory']
				? ( $binding['factory'] )( $this )
				: $this->autowire( $id );

			if ( true === $binding['singleton'] ) {
				$this->instances[ $id ] = $instance;
			}

			return $instance;
		}

		$instance               = $this->autowire( $id );
		$this->instances[ $id ] = $instance;

		return $instance;
	}

	/**
	 * A new `$class_name`, its constructor's dependencies resolved through the container.
	 *
	 * @template T of object
	 * @param class-string<T> $class_name
	 * @return T
	 */
	private function autowire( string $class_name ) {
		if ( isset( $this->resolving[ $class_name ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new \RuntimeException( "Durabl: circular dependency detected for {$class_name}." );
		}

		// class-string is a docblock contract: an unknown name still arrives at runtime.
		if ( ! self::declared( $class_name ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new \RuntimeException( "Durabl: class {$class_name} does not exist." );
		}

		$reflection = new \ReflectionClass( $class_name );

		if ( ! $reflection->isInstantiable() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new \RuntimeException( "Durabl: {$class_name} is not instantiable." );
		}

		$constructor = $reflection->getConstructor();

		if ( null === $constructor ) {
			return new $class_name();
		}

		$this->resolving[ $class_name ] = true;
		try {
			$instance = $reflection->newInstanceArgs(
				array_map(
					function ( \ReflectionParameter $p ) {
						return $this->resolve_param( $p );
					},
					$constructor->getParameters()
				)
			);
		} finally {
			unset( $this->resolving[ $class_name ] );
		}

		return $instance;
	}

	/**
	 * Whether `$name` names a class, an interface or a trait, loading it if needed:
	 * what ReflectionClass accepts.
	 *
	 * @phpstan-assert-if-true class-string $name
	 */
	private static function declared( string $name ): bool {
		return class_exists( $name ) || interface_exists( $name ) || trait_exists( $name );
	}

	/**
	 * Resolve a constructor parameter through the container or its default value.
	 *
	 * @return mixed
	 */
	private function resolve_param( \ReflectionParameter $param ) {
		$type = $param->getType();

		if ( $type instanceof \ReflectionNamedType && ! $type->isBuiltin() ) {
			$class_name = $type->getName();
			if ( ! self::declared( $class_name ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new \RuntimeException( "Durabl: class {$class_name} does not exist." );
			}

			return $this->make( $class_name );
		}

		if ( $param->isDefaultValueAvailable() ) {
			return $param->getDefaultValue();
		}

		$class     = $param->getDeclaringClass();
		$declaring = null !== $class ? $class->getName() : 'unknown';
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		throw new \RuntimeException( "Durabl: cannot resolve \${$param->getName()} in {$declaring}." );
	}
}
