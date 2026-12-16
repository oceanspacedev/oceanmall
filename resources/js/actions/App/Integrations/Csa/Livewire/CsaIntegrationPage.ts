import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../../wayfinder'
/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
const CsaIntegrationPage = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: CsaIntegrationPage.url(options),
    method: 'get',
})

CsaIntegrationPage.definition = {
    methods: ["get","head"],
    url: '/cpanel/integrations/csa',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
CsaIntegrationPage.url = (options?: RouteQueryOptions) => {
    return CsaIntegrationPage.definition.url + queryParams(options)
}

/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
CsaIntegrationPage.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: CsaIntegrationPage.url(options),
    method: 'get',
})

/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
CsaIntegrationPage.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: CsaIntegrationPage.url(options),
    method: 'head',
})

/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
const CsaIntegrationPageForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: CsaIntegrationPage.url(options),
    method: 'get',
})

/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
CsaIntegrationPageForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: CsaIntegrationPage.url(options),
    method: 'get',
})

/**
* @see \App\Integrations\Csa\Livewire\CsaIntegrationPage::__invoke
* @see app/Integrations/Csa/Livewire/CsaIntegrationPage.php:7
* @route '/cpanel/integrations/csa'
*/
CsaIntegrationPageForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: CsaIntegrationPage.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

CsaIntegrationPage.form = CsaIntegrationPageForm

export default CsaIntegrationPage