# Plugins de IDE

## Plugins para PhpStorm

### Plugin Hyperf Base

Você pode instalar o plugin [Hyperf Base](https://github.com/tw2066/idea-plugin-hyperf) no PhpStorm para obter autocompletar, navegação e suporte a comandos rápidos para o framework Hyperf. Principais recursos:

- Rotas: autocompletar e navegação para `Controller@action` em `Router::get/post/...`
- Chaves de configuração: indexação, autocompletar e navegação para o helper `config()` e `ConfigInterface::get()/has()` (suporta subdiretórios e nomes de arquivo separados por ponto no 3.1+)
- Chaves de tradução: indexação, autocompletar e navegação para `trans()` / `__()` e `TranslatorInterface::trans()`
- Variáveis de ambiente: autocompletar e navegação para chaves de `env()` (indexa o arquivo `.env` do projeto)
- Regras de validação: autocompletar e documentação de hover em chinês para strings de regras em `FormRequest::rules()`, `ValidatorFactory::make()/validate()` e `$scenes`
- Caminhos BASE_PATH: autocompletar e navegação para diretórios/arquivos em cadeias de concatenação `BASE_PATH . '/a/b'`
- Templates de view: autocompletar e navegação para nomes de templates em `view()`, `RenderInterface::render()`, etc. (sintaxe de ponto + namespaces `pkg::name`)
- Aspectos AOP: navegação e autocompletar de nomes de métodos para strings `'FQN::method'` em atributos `#[Aspect]` e propriedades de `AbstractAspect`
- Listeners de cache: autocompletar e navegação mútua para nomes de listeners entre `#[Cacheable(listener: "...")]` e `DeleteListenerEvent`
- Bindings de DI: passar o mouse sobre uma interface mostra um link para a classe de implementação efetiva no popup de documentação
- Crontab: autocompletar e navegação para nomes de métodos `callback`; passar o mouse sobre uma expressão `rule` mostra as próximas 5 execuções
- Menu superior do Hyperf: execute a geração de código (`gen:*`) e comandos comuns (`migrate`, `start`, `describe:routes`, etc.) no Terminal integrado com um clique
- Marcador de linha de comando: um botão de execução ao lado do nome da classe de subclasses de `Hyperf\Command\Command`; clique para executar o comando diretamente

### Plugin de Banco de Dados

Você pode instalar o plugin [Hyperf Query](https://github.com/tw2066/hyperf-query-intellij) no PhpStorm para fornecer integração com banco de dados para o query builder do Hyperf. Ele funciona com o DataGrip para fornecer autocompletar para schemas, tabelas, views e colunas do banco de dados:

- Autocompletar de schemas, tabelas, views e colunas para métodos de query e schema builder
- Autocompletar para migrations
- Inspeção de elementos de banco de dados desconhecidos
- Suporte a aliases de tabela
- Resolução de nomes de tabela a partir do model para métodos do builder
- Resolução de nomes de tabelas de relação do model para métodos de closure de relação do builder
- Vinculação de texto com elementos do banco de dados para navegação (Ctrl+Clique)
- Prefixo de tabela e filtragem de datasource configuráveis

Instalação: `Preferences` > `Plugins` > `Marketplace`, pesquise por **Hyperf Base** / **Hyperf Query** e clique em **Install Plugin**. Após a instalação, é recomendável configurar seus data sources e filtrar os que deseja usar nas configurações do plugin.
