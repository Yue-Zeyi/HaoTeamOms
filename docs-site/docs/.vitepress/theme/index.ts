import DefaultTheme from 'vitepress/theme'
import AnnotatedImage from './AnnotatedImage.vue'
import './custom.css'

export default {
  extends: DefaultTheme,
  enhanceApp({ app }) {
    app.component('AnnotatedImage', AnnotatedImage)
  },
}
