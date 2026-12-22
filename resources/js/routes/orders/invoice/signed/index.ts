import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\OrderInvoiceController::legacy
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
export const legacy = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: legacy.url(args, options),
    method: 'get',
})

legacy.definition = {
    methods: ["get","head"],
    url: '/orders/{number}/invoice/signed',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\OrderInvoiceController::legacy
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
legacy.url = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { number: args }
    }

    if (Array.isArray(args)) {
        args = {
            number: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        number: args.number,
    }

    return legacy.definition.url
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\OrderInvoiceController::legacy
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
legacy.get = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: legacy.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::legacy
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
legacy.head = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: legacy.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::legacy
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
const legacyForm = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: legacy.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::legacy
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
legacyForm.get = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: legacy.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\OrderInvoiceController::legacy
* @see app/Http/Controllers/OrderInvoiceController.php:61
* @route '/orders/{number}/invoice/signed'
*/
legacyForm.head = (args: { number: string | number } | [number: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: legacy.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

legacy.form = legacyForm

const signed = {
    legacy: Object.assign(legacy, legacy),
}

export default signed