/**
 * The canonical names of the model of the ports.
 *
 * Two resolvers read the env files of the repository: the model of the
 * ports (`config/devPorts.ts`) and the model of the variables
 * (`config/envVars.ts`). Both have to know the same names, because a
 * name that only one of them knows is a declaration that no report
 * names: the resolver that ignores it says nothing, and the resolver
 * that does not know it never looks for it.
 *
 * This module is the single source of those names. It imports nothing,
 * so any module can derive its list from it without creating a cycle,
 * and the two models agree by construction.
 */

/**
 * The name of the variable that carries the frontend port.
 */
export const FRONT_PORT_KEY = 'FRONT_PORT'

/**
 * The name of the variable that carries the backend port in the shell.
 */
export const BACK_PORT_KEY = 'BACK_PORT'

/**
 * The name of the variable that carries the backend port in Laravel.
 */
export const SERVER_PORT_KEY = 'SERVER_PORT'

/**
 * The name of the variable that overrides the proxy target.
 */
export const PROXY_TARGET_KEY = 'VITE_GLITCHVY_PROXY_TARGET'

/**
 * The names that the model of the ports owns: the model of the ports
 * resolves them and reports the declarations that do not apply, and the
 * model of the variables leaves them alone.
 */
export const PORT_OWNED_VARIABLES: readonly string[] = [
  FRONT_PORT_KEY,
  BACK_PORT_KEY,
  SERVER_PORT_KEY,
  PROXY_TARGET_KEY,
]
