import { createApp } from 'vue'
import App from './App.vue'
import './style.css'

if (window.location.hostname === '198.18.0.1' && window.location.port === '8082') {
  window.location.replace(`http://localhost:8082${window.location.pathname}${window.location.search}${window.location.hash}`)
}

createApp(App).mount('#app')
