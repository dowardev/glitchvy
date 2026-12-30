/**
 * The `serve:before` hook of the Ionic CLI.
 *
 * The CLI loads this file inside its own process, before it computes the
 * port of the dev server, and hands it the options of the server. The hook
 * gives the CLI the port of this project, so a direct `ionic serve` obeys
 * the same model as `pnpm dev:admin`: the option of the command line,
 * then the shell, then the env file of the mode, then the default.
 *
 * The decision lives in `front/config/ionicServeBefore.ts`, next to the
 * resolver of the model that every other entry point of the frontend
 * uses, and its tests live in `front/tests/ionicServeBefore.spec.ts`.
 */
import { serveBefore } from '../config/ionicServeBefore.ts'

export default serveBefore
