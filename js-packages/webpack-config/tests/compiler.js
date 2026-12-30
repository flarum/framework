import path from 'path';
import webpack from 'webpack';
import { createFsFromVolume, Volume } from 'memfs';
import * as fs from 'fs';

const compile = (fixture, options = {}) => {
  const compiler = webpack({
    context: __dirname,
    entry: `./${fixture}`,
    output: {
      path: path.resolve(__dirname),
      filename: 'bundle.js',
    },
    module: {
      rules: [
        {
          test: /\.c?js$/,
          use: {
            loader: path.resolve(__dirname, '../src/autoExportLoader.cjs'),
            options: {
              composerPath: '../../composer.json',
              ...options,
            },
          },
        },
      ],
    },
    optimization: {
      minimize: false,
      minimizer: [],
    },
  });

  compiler.outputFileSystem = createFsFromVolume(new Volume());
  compiler.outputFileSystem.join = path.join.bind(path);

  return new Promise((resolve, reject) => {
    compiler.run((err, stats) => {
      if (err) reject(err);
      if (stats.hasErrors()) reject(stats.toJson().errors);

      const outputFilepath = path.join(compiler.options.output.path, compiler.options.output.filename);
      stats.finalOutput = compiler.outputFileSystem.readFileSync(outputFilepath, 'utf-8');

      resolve(stats);
    });
  });
};

export default compile;

// Fixtures are written as Babel leaves them, as nothing here runs it.
export const registered = async (fixture, options) => {
  const { finalOutput } = await compile(fixture, options);
  const added = [];

  new Function('flarum', finalOutput)({
    reg: { add: (namespace, id, value) => added.push({ id, value }) },
  });

  return added;
};
