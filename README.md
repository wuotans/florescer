# Florescer — Minha jornada FIV

Aplicativo web responsivo para acompanhamento educativo da fertilização in vitro. HTML/CSS/JavaScript, backend PHP e MySQL/MariaDB.

## Fluxo da clínica e da paciente

- A clínica possui acesso próprio e cadastra suas pacientes. Não há cadastro público.
- Cada conta da paciente recebe uma senha temporária, exibida uma vez à clínica, e deve alterá-la no primeiro acesso. Entregue-a por canal seguro; o sistema não envia e-mail.
- No portal, a clínica define a etapa atual, início do tratamento e da etapa, etapas não aplicáveis, orientações, consultas, ultrassons, exames, procedimentos e medicações já prescritas (nome, dose/via/orientações, datas e horário). Para vários horários, cadastre um item por horário.
- A paciente acompanha o plano publicado. Pode confirmar medicamentos e compromissos, registrar sentimentos e manter seu diário privado; não pode alterar a etapa, prescrição ou agendamento. O servidor verifica papéis e vínculo com a clínica, não apenas a interface.
- A tela da paciente atualiza as informações ao retornar ao app e periodicamente enquanto aberta, sem sobrescrever formulários em edição. Não há notificações push/e-mail/SMS.
- Cada clínica enxerga apenas suas próprias pacientes. A clínica vê confirmações registradas pela paciente, mas não lê seu diário emocional. A confirmação é autorrelatada, não comprovação de administração clínica.
- A publicação usa controle de revisão; mudanças simultâneas exigem recarregamento. Alterações em itens de agenda ou medicação reiniciam as respectivas confirmações para evitar associar confirmações antigas ao plano modificado.

## Instalação na HostGator (cPanel)

1. PHP **8.2+**, com PDO MySQL e OpenSSL.
2. Crie banco e usuário MySQL com senha forte. Importe `database/schema.sql` em um banco vazio.
   - **Atualização de uma instalação da versão anterior:** faça backup e execute `database/migration_002.sql` uma única vez. Contas antigas ficam sem vínculo com uma clínica; não são acessíveis por nenhuma clínica. Para uso futuro, atribua vínculos somente após verificar autorização e identidade, e revise/publice o plano. Não execute a migração em uma instalação nova.
3. Publique `index.html`, `style.css`, `app.js`, `pwa.js`, `sw.js`, `offline.html`, `manifest.webmanifest`, `icons/`, `.htaccess` e `api/` no diretório do domínio/subdomínio. Inclua arquivos ocultos. Não publique `database/`, `tools/`, `tests/` ou `.github/`.
4. Configure `api/config.php` a partir de `api/config.example.php`, preferencialmente fora de public_html com a variável `FLORESCER_CONFIG_FILE`. Nunca versione o arquivo real.
5. Gere uma chave exclusiva de 32 bytes: `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'` e informe em `app_key`. Mantenha backup protegido da chave, separado do banco; se perdida, não será possível recuperar as jornadas criptografadas.
6. Ative HTTPS/AutoSSL. O app exige HTTPS fora do localhost.
7. **Criar a clínica inicial:** no terminal SSH/cPanel, mantenha `tools/create-clinic.php` e a configuração fora da raiz pública. Se o script estiver em diretório separado, defina `FLORESCER_CONFIG_FILE` com o caminho absoluto do config. Execute:
   ```bash
   php tools/create-clinic.php "Nome da Clínica" equipe@exemplo.com
   ```
   O comando gera senha temporária, exibida somente naquele momento. Use-a para acessar a clínica e alterá-la. Não exponha a saída em logs compartilhados. Repita com outro e-mail para criar outra clínica isolada.
8. No portal, crie uma paciente fictícia, publique um plano e teste o login da paciente. Utilize bancos e contas de teste antes de liberar o aplicativo.
9. Limite as permissões de runtime do usuário MySQL a SELECT, INSERT, UPDATE, DELETE após instalação/migração.

Variáveis opcionais de configuração: `FLORESCER_DB_HOST`, `FLORESCER_DB_PORT`, `FLORESCER_DB_NAME`, `FLORESCER_DB_USER`, `FLORESCER_DB_PASSWORD`, `FLORESCER_APP_KEY` (Base64). Cadastro público permanentemente desativado.

## Instalação no Android e iPhone (PWA)

A mesma aplicação web é instalável na tela inicial em navegadores compatíveis. Ela abre em modo standalone, com ícone Florescer, e utiliza o mesmo backend, conta e plano da clínica.

- **Android:** abra o endereço HTTPS no Google Chrome e toque em **Instalar aplicativo no celular**. Se o navegador não exibir o prompt, use o menu do Chrome e selecione **Instalar app** ou **Adicionar à tela inicial**.
- **iPhone/iPad:** abra o endereço HTTPS no Safari, toque em **Compartilhar → Adicionar à Tela de Início** e, se disponível, ative **Abrir como App da Web**.
- **Internet obrigatória:** o service worker armazena apenas a página pública de falta de conexão. Nunca persiste respostas da API, prescrições, agenda, credenciais ou informações de pacientes no Cache Storage; o backend usa respostas sem cache. Não use o app offline para tomar decisões clínicas.
- Para publicação em Google Play ou App Store, serão necessárias etapas específicas de empacotamento, contas de desenvolvedor, testes em dispositivos e revisão das lojas. Esta versão não é um APK nem um IPA.
- Valide a instalação e a autenticação em um Android e um iPhone reais depois de publicar em HTTPS.
- Referências: [Instalação PWA](https://web.dev/learn/pwa/installation) e [Apple — App da Web](https://support.apple.com/guide/iphone/iphea86e5236/ios).

## Desenvolvimento local e testes

Em banco descartável, configure o ambiente, importe o schema, execute `php -S 127.0.0.1:8080` e abra http://127.0.0.1:8080. Apenas localmente, defina `FLORESCER_ALLOW_INSECURE_LOCALHOST=true`.

- `node --check app.js` e `node --test tests/pwa.test.cjs`
- `php -l api/index.php` e `php -l tools/create-clinic.php`
- `python3 tests/integration.py` (cria duas clínicas e uma paciente fictícia no banco de testes)

O workflow GitHub Actions realiza validação de sintaxe e testes de integração MySQL, incluindo permissões, isolamento, publicação e proteção contra alteração do plano pela paciente.

## Segurança e limitações

**Ambiente de avaliação, não apto a produção clínica.** Utilize exclusivamente dados fictícios. Há hash de senha, consultas preparadas, sessão segura, CSRF, limitação de tentativas, criptografia autenticada da jornada (AES-256-GCM) e escopo por clínica. O e-mail e os vínculos de conta não são criptografados por campo. A paciente deve solicitar a exclusão de dados à clínica; o fluxo de atendimento e retenção ainda precisa ser implantado.

Antes da operação real, faça revisão profissional de conteúdo, segurança e privacidade, definição de papéis e obrigações LGPD, auditoria clínica e histórico imutável de alterações, políticas de acesso e backup, recuperação de senha, MFA, verificação de identidade, múltiplos perfis profissionais dentro da mesma clínica, consentimentos e resposta a incidentes. A versão atual possui uma conta de equipe por clínica provisionada pelo CLI. O aplicativo não emite prescrição ou diagnóstico, não decide doses, datas ou etapas automaticamente e não substitui acompanhamento profissional.

## Referências educativas

- [NHS — IVF](https://www.nhs.uk/tests-and-treatments/ivf/)
- [HFEA — In vitro fertilisation](https://www.hfea.gov.uk/treatments/explore-all-treatments/in-vitro-fertilisation-ivf/)
