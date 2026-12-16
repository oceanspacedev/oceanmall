import Http from './Http'
import Livewire from './Livewire'
import Integrations from './Integrations'

const App = {
    Http: Object.assign(Http, Http),
    Livewire: Object.assign(Livewire, Livewire),
    Integrations: Object.assign(Integrations, Integrations),
}

export default App