import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../wayfinder'
/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
export const csa = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: csa.url(options),
    method: 'get',
})

csa.definition = {
    methods: ["get","head"],
    url: '/cpanel/integrations/csa',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
csa.url = (options?: RouteQueryOptions) => {
    return csa.definition.url + queryParams(options)
}

/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
csa.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: csa.url(options),
    method: 'get',
})

/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
csa.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: csa.url(options),
    method: 'head',
})

/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
const csaForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: csa.url(options),
    method: 'get',
})

/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
csaForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: csa.url(options),
    method: 'get',
})

/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
csaForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: csa.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

csa.form = csaForm

const integrations = {
    csa: Object.assign(csa, csa),
}

export default integrations