<?php
/**
 * Container
 *
 * Dependency injection container implementing PSR-11.
 *
 * @package Crateship\Core
 */

namespace Crateship\Core;

use Psr\Container\ContainerInterface;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Container Class
 */
class Container implements ContainerInterface {

	/**
	 * Service bindings.
	 *
	 * @var array
	 */
	private $bindings = array();

	/**
	 * Singleton instances.
	 *
	 * @var array
	 */
	private $instances = array();

	/**
	 * Aliases.
	 *
	 * @var array
	 */
	private $aliases = array();

	/**
	 * Bind a service to the container.
	 *
	 * @param string $abstract Service identifier.
	 * @param mixed  $concrete Concrete implementation or closure.
	 * @param bool   $shared Whether to share the instance.
	 * @return void
	 */
	public function bind( $abstract, $concrete = null, $shared = false ) {
		if ( null === $concrete ) {
			$concrete = $abstract;
		}

		$this->bindings[ $abstract ] = array(
			'concrete' => $concrete,
			'shared'   => $shared,
		);
	}

	/**
	 * Bind a singleton to the container.
	 *
	 * @param string $abstract Service identifier.
	 * @param mixed  $concrete Concrete implementation or closure.
	 * @return void
	 */
	public function singleton( $abstract, $concrete = null ) {
		$this->bind( $abstract, $concrete, true );
	}

	/**
	 * Register an alias for a service.
	 *
	 * @param string $alias Alias name.
	 * @param string $abstract Service identifier.
	 * @return void
	 */
	public function alias( $alias, $abstract ) {
		$this->aliases[ $alias ] = $abstract;
	}

	/**
	 * Resolve a service from the container.
	 *
	 * @param string $abstract Service identifier.
	 * @return mixed
	 * @throws \InvalidArgumentException If service not found.
	 */
	public function get( $abstract ) {
		// Check for alias.
		if ( isset( $this->aliases[ $abstract ] ) ) {
			$abstract = $this->aliases[ $abstract ];
		}

		// Return existing instance if shared.
		if ( isset( $this->instances[ $abstract ] ) ) {
			return $this->instances[ $abstract ];
		}

		// Check if binding exists.
		if ( ! isset( $this->bindings[ $abstract ] ) ) {
			throw new \InvalidArgumentException( sprintf( 'Service "%s" not found in container.', $abstract ) );
		}

		$concrete = $this->bindings[ $abstract ]['concrete'];
		$shared = $this->bindings[ $abstract ]['shared'];

		// Build the concrete.
		$instance = $this->build( $concrete );

		// Store if shared.
		if ( $shared ) {
			$this->instances[ $abstract ] = $instance;
		}

		return $instance;
	}

	/**
	 * Build a concrete implementation.
	 *
	 * @param mixed $concrete Concrete implementation.
	 * @return mixed
	 */
	private function build( $concrete ) {
		// If it's a closure, resolve it.
		if ( $concrete instanceof \Closure ) {
			return $concrete( $this );
		}

		// If it's a class name, instantiate it.
		if ( is_string( $concrete ) && class_exists( $concrete ) ) {
			return $this->instantiate( $concrete );
		}

		// Return as-is.
		return $concrete;
	}

	/**
	 * Instantiate a class with dependency injection.
	 *
	 * @param string $class Class name.
	 * @return object
	 */
	private function instantiate( $class ) {
		$reflector = new \ReflectionClass( $class );

		if ( ! $reflector->isInstantiable() ) {
			throw new \InvalidArgumentException( sprintf( 'Class "%s" is not instantiable.', $class ) );
		}

		$constructor = $reflector->getConstructor();

		if ( null === $constructor ) {
			return new $class();
		}

		$parameters = $constructor->getParameters();
		$dependencies = $this->resolve_dependencies( $parameters );

		return $reflector->newInstanceArgs( $dependencies );
	}

	/**
	 * Resolve constructor dependencies.
	 *
	 * @param \ReflectionParameter[] $parameters Constructor parameters.
	 * @return array
	 */
	private function resolve_dependencies( $parameters ) {
		$dependencies = array();

		foreach ( $parameters as $parameter ) {
			$dependency = $parameter->getClass();

			if ( $dependency ) {
				$dependencies[] = $this->get( $dependency->name );
			} elseif ( $parameter->isDefaultValueAvailable() ) {
				$dependencies[] = $parameter->getDefaultValue();
			} else {
				throw new \InvalidArgumentException( sprintf( 'Cannot resolve dependency "%s".', $parameter->name ) );
			}
		}

		return $dependencies;
	}

	/**
	 * Check if a service exists in the container.
	 *
	 * @param string $abstract Service identifier.
	 * @return bool
	 */
	public function has( $abstract ): bool {
		// Check for alias.
		if ( isset( $this->aliases[ $abstract ] ) ) {
			$abstract = $this->aliases[ $abstract ];
		}

		return isset( $this->bindings[ $abstract ] ) || isset( $this->instances[ $abstract ] );
	}

	/**
	 * Check if a service is a shared instance.
	 *
	 * @param string $abstract Service identifier.
	 * @return bool
	 */
	public function is_shared( $abstract ) {
		if ( isset( $this->aliases[ $abstract ] ) ) {
			$abstract = $this->aliases[ $abstract ];
		}

		return isset( $this->instances[ $abstract ] ) ||
		       ( isset( $this->bindings[ $abstract ] ) && $this->bindings[ $abstract ]['shared'] );
	}

	/**
	 * Remove a service from the container.
	 *
	 * @param string $abstract Service identifier.
	 * @return void
	 */
	public function forget( $abstract ) {
		if ( isset( $this->aliases[ $abstract ] ) ) {
			$abstract = $this->aliases[ $abstract ];
		}

		unset( $this->bindings[ $abstract ] );
		unset( $this->instances[ $abstract ] );
	}

	/**
	 * Clear all bindings and instances.
	 *
	 * @return void
	 */
	public function flush() {
		$this->bindings = array();
		$this->instances = array();
		$this->aliases = array();
	}
}
