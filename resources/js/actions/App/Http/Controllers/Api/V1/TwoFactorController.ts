import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::show
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:26
* @route '/api/v1/auth/two-factor'
*/
export const show = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/api/v1/auth/two-factor',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::show
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:26
* @route '/api/v1/auth/two-factor'
*/
show.url = (options?: RouteQueryOptions) => {
    return show.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::show
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:26
* @route '/api/v1/auth/two-factor'
*/
show.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::show
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:26
* @route '/api/v1/auth/two-factor'
*/
show.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::show
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:26
* @route '/api/v1/auth/two-factor'
*/
const showForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::show
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:26
* @route '/api/v1/auth/two-factor'
*/
showForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::show
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:26
* @route '/api/v1/auth/two-factor'
*/
showForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

show.form = showForm

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::enable
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:36
* @route '/api/v1/auth/two-factor/enable'
*/
export const enable = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: enable.url(options),
    method: 'post',
})

enable.definition = {
    methods: ["post"],
    url: '/api/v1/auth/two-factor/enable',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::enable
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:36
* @route '/api/v1/auth/two-factor/enable'
*/
enable.url = (options?: RouteQueryOptions) => {
    return enable.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::enable
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:36
* @route '/api/v1/auth/two-factor/enable'
*/
enable.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: enable.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::enable
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:36
* @route '/api/v1/auth/two-factor/enable'
*/
const enableForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: enable.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::enable
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:36
* @route '/api/v1/auth/two-factor/enable'
*/
enableForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: enable.url(options),
    method: 'post',
})

enable.form = enableForm

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::confirm
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:67
* @route '/api/v1/auth/two-factor/confirm'
*/
export const confirm = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: confirm.url(options),
    method: 'post',
})

confirm.definition = {
    methods: ["post"],
    url: '/api/v1/auth/two-factor/confirm',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::confirm
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:67
* @route '/api/v1/auth/two-factor/confirm'
*/
confirm.url = (options?: RouteQueryOptions) => {
    return confirm.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::confirm
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:67
* @route '/api/v1/auth/two-factor/confirm'
*/
confirm.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: confirm.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::confirm
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:67
* @route '/api/v1/auth/two-factor/confirm'
*/
const confirmForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: confirm.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::confirm
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:67
* @route '/api/v1/auth/two-factor/confirm'
*/
confirmForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: confirm.url(options),
    method: 'post',
})

confirm.form = confirmForm

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::recoveryCodes
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:125
* @route '/api/v1/auth/two-factor/recovery-codes'
*/
export const recoveryCodes = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: recoveryCodes.url(options),
    method: 'post',
})

recoveryCodes.definition = {
    methods: ["post"],
    url: '/api/v1/auth/two-factor/recovery-codes',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::recoveryCodes
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:125
* @route '/api/v1/auth/two-factor/recovery-codes'
*/
recoveryCodes.url = (options?: RouteQueryOptions) => {
    return recoveryCodes.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::recoveryCodes
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:125
* @route '/api/v1/auth/two-factor/recovery-codes'
*/
recoveryCodes.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: recoveryCodes.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::recoveryCodes
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:125
* @route '/api/v1/auth/two-factor/recovery-codes'
*/
const recoveryCodesForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: recoveryCodes.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::recoveryCodes
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:125
* @route '/api/v1/auth/two-factor/recovery-codes'
*/
recoveryCodesForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: recoveryCodes.url(options),
    method: 'post',
})

recoveryCodes.form = recoveryCodesForm

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::regenerateRecoveryCodes
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:147
* @route '/api/v1/auth/two-factor/recovery-codes/regenerate'
*/
export const regenerateRecoveryCodes = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: regenerateRecoveryCodes.url(options),
    method: 'post',
})

regenerateRecoveryCodes.definition = {
    methods: ["post"],
    url: '/api/v1/auth/two-factor/recovery-codes/regenerate',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::regenerateRecoveryCodes
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:147
* @route '/api/v1/auth/two-factor/recovery-codes/regenerate'
*/
regenerateRecoveryCodes.url = (options?: RouteQueryOptions) => {
    return regenerateRecoveryCodes.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::regenerateRecoveryCodes
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:147
* @route '/api/v1/auth/two-factor/recovery-codes/regenerate'
*/
regenerateRecoveryCodes.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: regenerateRecoveryCodes.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::regenerateRecoveryCodes
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:147
* @route '/api/v1/auth/two-factor/recovery-codes/regenerate'
*/
const regenerateRecoveryCodesForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: regenerateRecoveryCodes.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::regenerateRecoveryCodes
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:147
* @route '/api/v1/auth/two-factor/recovery-codes/regenerate'
*/
regenerateRecoveryCodesForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: regenerateRecoveryCodes.url(options),
    method: 'post',
})

regenerateRecoveryCodes.form = regenerateRecoveryCodesForm

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::disable
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:173
* @route '/api/v1/auth/two-factor'
*/
export const disable = (options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: disable.url(options),
    method: 'delete',
})

disable.definition = {
    methods: ["delete"],
    url: '/api/v1/auth/two-factor',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::disable
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:173
* @route '/api/v1/auth/two-factor'
*/
disable.url = (options?: RouteQueryOptions) => {
    return disable.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::disable
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:173
* @route '/api/v1/auth/two-factor'
*/
disable.delete = (options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: disable.url(options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::disable
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:173
* @route '/api/v1/auth/two-factor'
*/
const disableForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: disable.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'DELETE',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Api\V1\TwoFactorController::disable
* @see app/Http/Controllers/Api/V1/TwoFactorController.php:173
* @route '/api/v1/auth/two-factor'
*/
disableForm.delete = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: disable.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'DELETE',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'post',
})

disable.form = disableForm

const TwoFactorController = { show, enable, confirm, recoveryCodes, regenerateRecoveryCodes, disable }

export default TwoFactorController