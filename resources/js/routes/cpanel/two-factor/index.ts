import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Cpanel\StaffTwoFactorChallengeController::show
* @see app/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.php:28
* @route '/cpanel/two-factor-challenge'
*/
export const show = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/cpanel/two-factor-challenge',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Cpanel\StaffTwoFactorChallengeController::show
* @see app/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.php:28
* @route '/cpanel/two-factor-challenge'
*/
show.url = (options?: RouteQueryOptions) => {
    return show.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Cpanel\StaffTwoFactorChallengeController::show
* @see app/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.php:28
* @route '/cpanel/two-factor-challenge'
*/
show.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Cpanel\StaffTwoFactorChallengeController::show
* @see app/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.php:28
* @route '/cpanel/two-factor-challenge'
*/
show.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Cpanel\StaffTwoFactorChallengeController::show
* @see app/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.php:28
* @route '/cpanel/two-factor-challenge'
*/
const showForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Cpanel\StaffTwoFactorChallengeController::show
* @see app/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.php:28
* @route '/cpanel/two-factor-challenge'
*/
showForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Cpanel\StaffTwoFactorChallengeController::show
* @see app/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.php:28
* @route '/cpanel/two-factor-challenge'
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
* @see \App\Http\Controllers\Cpanel\StaffTwoFactorChallengeController::store
* @see app/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.php:41
* @route '/cpanel/two-factor-challenge'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/cpanel/two-factor-challenge',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Cpanel\StaffTwoFactorChallengeController::store
* @see app/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.php:41
* @route '/cpanel/two-factor-challenge'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Cpanel\StaffTwoFactorChallengeController::store
* @see app/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.php:41
* @route '/cpanel/two-factor-challenge'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Cpanel\StaffTwoFactorChallengeController::store
* @see app/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.php:41
* @route '/cpanel/two-factor-challenge'
*/
const storeForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Cpanel\StaffTwoFactorChallengeController::store
* @see app/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.php:41
* @route '/cpanel/two-factor-challenge'
*/
storeForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: store.url(options),
    method: 'post',
})

store.form = storeForm

const twoFactor = {
    show: Object.assign(show, show),
    store: Object.assign(store, store),
}

export default twoFactor