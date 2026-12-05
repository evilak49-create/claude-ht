import {build} from 'esbuild';

// The PHP release serves this checked-in asset without requiring a Node runtime.
await build({
    entryPoints: ['resources/js/admin-pro.jsx'],
    outfile: 'public/js/admin-pro.js',
    bundle: true,
    minify: true,
    legalComments: 'eof',
    target: ['es2020'],
    define: {'process.env.NODE_ENV': '"production"'},
});
